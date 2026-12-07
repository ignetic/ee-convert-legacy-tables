<?php

/**
 * Convert Legacy Tables: field storage converter
 *
 * Moves a field's data between legacy storage (one column set in exp_channel_data,
 * exp_category_field_data or exp_member_data) and its own per-field table, in either
 * direction, with a dry run, verification before anything is dropped, optional
 * per-field backups, and a catch-up pass for rows written while the storage flag flips.
 *
 * Works on a plain PDO connection (exceptions on), so it can run inside EE (CP or CLI)
 * or against a throwaway database in tests. EE-specific work (clearing caches) is done
 * through the $after_change callback.
 *
 * @package convert_legacy_tables
 * @author  Simon Andersohn
 */
class Clt_converter
{
	use Clt_tidy;

	const TO_TABLE = 'to_table';
	const TO_LEGACY = 'to_legacy';
	const TIDY = 'tidy';

	public static $types = array(
		'channels' => array(
			'fields_table' => 'channel_fields',
			'data_table'   => 'channel_data',
			'table_prefix' => 'channel_data_field_',
			'fk'           => 'entry_id',
			'col_prefix'   => '',
		),
		'categories' => array(
			'fields_table' => 'category_fields',
			'data_table'   => 'category_field_data',
			'table_prefix' => 'category_field_data_field_',
			'fk'           => 'cat_id',
			'col_prefix'   => '',
		),
		'members' => array(
			'fields_table' => 'member_fields',
			'data_table'   => 'member_data',
			'table_prefix' => 'member_data_field_',
			'fk'           => 'member_id',
			'col_prefix'   => 'm_',
		),
	);

	/** @var PDO */
	protected $pdo;
	protected $prefix;
	protected $charset;
	protected $collation;

	/** @var callable|null function($type, $field_id) called after a field's storage flag changes */
	protected $after_change;

	/** @var callable|null function($message) progress log */
	protected $logger;

	public function __construct(PDO $pdo, $dbprefix = 'exp_', $charset = 'utf8mb3', $collation = 'utf8mb3_unicode_ci')
	{
		$this->pdo = $pdo;
		$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->prefix = $dbprefix;
		$this->charset = $charset;
		$this->collation = $collation;
	}

	public function setAfterChange($callback)
	{
		$this->after_change = $callback;
	}

	public function setLogger($callback)
	{
		$this->logger = $callback;
	}

	// ------------------------------------------------------------------
	// Low-level helpers
	// ------------------------------------------------------------------

	public function prefix()
	{
		return $this->prefix;
	}

	protected function log($message)
	{
		if ($this->logger)
		{
			call_user_func($this->logger, $message);
		}
	}

	public function q($identifier)
	{
		return '`'.str_replace('`', '``', $identifier).'`';
	}

	public function t($table)
	{
		return $this->q($this->prefix.$table);
	}

	protected function rows($sql, array $params = array())
	{
		$st = $this->pdo->prepare($sql);
		$st->execute($params);
		return $st->fetchAll(PDO::FETCH_ASSOC);
	}

	protected function row($sql, array $params = array())
	{
		$rows = $this->rows($sql, $params);
		return $rows ? $rows[0] : NULL;
	}

	protected function value($sql, array $params = array())
	{
		$row = $this->row($sql, $params);
		return $row ? reset($row) : NULL;
	}

	protected function exec($sql, array $params = array())
	{
		$this->log($sql);
		if ($params)
		{
			$st = $this->pdo->prepare($sql);
			$st->execute($params);
			return $st->rowCount();
		}
		return $this->pdo->exec($sql);
	}

	public function tableExists($table_full)
	{
		return (bool) $this->value(
			'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
			array($table_full)
		);
	}

	/**
	 * Real column definitions, keyed by column name (SHOW FULL COLUMNS rows).
	 */
	public function columns($table_full, array $only = NULL)
	{
		$out = array();
		foreach ($this->rows('SHOW FULL COLUMNS FROM '.$this->q($table_full)) as $c)
		{
			if ($only === NULL || in_array($c['Field'], $only, TRUE))
			{
				$out[$c['Field']] = $c;
			}
		}
		return $out;
	}

	/**
	 * Column definition DDL copied from the real column (type with precision/scale,
	 * UNSIGNED, collation, NULL and default), not from PDO metadata.
	 */
	public function columnDdl(array $c, $force_null = FALSE)
	{
		$sql = $c['Type'];
		if ( ! empty($c['Collation']))
		{
			$sql .= ' COLLATE '.$c['Collation'];
		}

		$null = $force_null || $c['Null'] === 'YES';
		$sql .= $null ? ' NULL' : ' NOT NULL';

		$default = $c['Default'];
		if ($default !== NULL && strtoupper($default) !== 'NULL')
		{
			if (preg_match('/^(current_timestamp(\(\d*\))?|now\(\))$/i', $default))
			{
				$sql .= ' DEFAULT '.$default;
			}
			else
			{
				// MariaDB reports string defaults quoted in some versions
				if (preg_match("/^'(.*)'$/s", $default, $m))
				{
					$default = str_replace("''", "'", $m[1]);
				}
				$sql .= ' DEFAULT '.$this->pdo->quote($default);
			}
		}
		elseif ($null)
		{
			$sql .= ' DEFAULT NULL';
		}

		return $sql;
	}

	public function isTextType($type)
	{
		return (bool) preg_match('/^(var)?char|text|blob|^enum|^set|binary/i', $type);
	}

	/**
	 * SQL condition: the row holds data in this column.
	 * Text-like: not NULL and not ''. Numeric/date: not NULL (so 0 is kept).
	 */
	public function hasDataSql($alias, $col, $type)
	{
		$ref = $alias.'.'.$this->q($col);
		if ($this->isTextType($type))
		{
			return "({$ref} IS NOT NULL AND {$ref} <> '')";
		}
		return "({$ref} IS NOT NULL)";
	}

	/**
	 * Channels that use a channel field (directly or through a field group).
	 */
	public function channelsUsingField($field_id)
	{
		foreach (array('channels_channel_fields', 'channels_channel_field_groups', 'channel_field_groups_fields') as $t)
		{
			if ( ! $this->tableExists($this->prefix.$t))
			{
				return array();
			}
		}
		$rows = $this->rows(
			'SELECT channel_id FROM '.$this->t('channels_channel_fields').' WHERE field_id = ?
			 UNION
			 SELECT cg.channel_id FROM '.$this->t('channels_channel_field_groups').' cg
			 JOIN '.$this->t('channel_field_groups_fields').' gf ON gf.group_id = cg.group_id WHERE gf.field_id = ?',
			array((int) $field_id, (int) $field_id)
		);
		return array_map('intval', array_column($rows, 'channel_id'));
	}

	/**
	 * Which legacy rows to copy into the field table: rows with data, plus (as EE stores
	 * them) empty rows of entries whose channel uses the field. Categories and members:
	 * every row that is not NULL.
	 *
	 * $skip_stray (channels only): copy only rows of entries that exist in channel_titles
	 * and whose channel uses the field; stray and orphan rows stay behind (and in the backup).
	 */
	protected function copyCondSql($type, $field_id, array $n, array $id_col, $skip_stray = FALSE)
	{
		$has = $this->hasDataSql('d', $n['id'], $id_col['Type']);
		if ($type !== 'channels')
		{
			return '(d.'.$this->q($n['id']).' IS NOT NULL)';
		}
		$channels = $this->channelsUsingField($field_id);
		if ($skip_stray)
		{
			if ( ! $channels)
			{
				return '(1 = 0)';
			}
			return '(d.'.$this->q($n['id']).' IS NOT NULL AND d.`channel_id` IN ('.implode(',', $channels).')'
				.' AND EXISTS (SELECT 1 FROM '.$this->t('channel_titles').' ct WHERE ct.`entry_id` = d.`entry_id`))';
		}
		if ( ! $channels)
		{
			return $has;
		}
		return "({$has} OR (d.".$this->q($n['id']).' IS NOT NULL AND d.`channel_id` IN ('.implode(',', $channels).')))';
	}

	/**
	 * SQL condition: the column holds nothing yet (NULL, '' for text, or its default value).
	 */
	public function emptySql($alias, array $c)
	{
		$ref = $alias.'.'.$this->q($c['Field']);
		$parts = array("{$ref} IS NULL");
		if ($this->isTextType($c['Type']))
		{
			$parts[] = "{$ref} = ''";
		}
		elseif ($c['Default'] !== NULL && strtoupper($c['Default']) !== 'NULL' && is_numeric(trim($c['Default'], "'")))
		{
			$parts[] = "{$ref} = ".$this->pdo->quote(trim($c['Default'], "'"));
		}
		return '('.implode(' OR ', $parts).')';
	}

	// ------------------------------------------------------------------
	// Field info
	// ------------------------------------------------------------------

	public function typeConfig($type)
	{
		if ( ! isset(self::$types[$type]))
		{
			throw new InvalidArgumentException("Unknown field type group: {$type}");
		}
		return self::$types[$type];
	}

	public function field($type, $field_id)
	{
		$cfg = $this->typeConfig($type);
		$p = $cfg['col_prefix'];
		return $this->row(
			'SELECT * FROM '.$this->t($cfg['fields_table']).' WHERE '.$this->q($p.'field_id').' = ?',
			array((int) $field_id)
		);
	}

	/**
	 * Every field with its current storage: legacy, table, both, or none.
	 */
	public function fields($type)
	{
		$cfg = $this->typeConfig($type);
		$p = $cfg['col_prefix'];

		$legacy_cols = array_keys($this->columns($this->prefix.$cfg['data_table']));
		$tables = array();
		foreach ($this->rows(
			'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?',
			array(str_replace('_', '\\_', $this->prefix.$cfg['table_prefix']).'%')
		) as $r)
		{
			$tables[$r['TABLE_NAME']] = TRUE;
		}

		$fluid_ids = array();
		if ($type === 'channels' && $this->tableExists($this->prefix.'fluid_field_data'))
		{
			foreach ($this->rows('SELECT DISTINCT field_id FROM '.$this->t('fluid_field_data')) as $r)
			{
				$fluid_ids[(int) $r['field_id']] = TRUE;
			}
		}

		$out = array();
		foreach ($this->rows('SELECT * FROM '.$this->t($cfg['fields_table']).' ORDER BY '.$this->q($p.'field_id')) as $f)
		{
			$id = (int) $f[$p.'field_id'];
			$in_legacy = in_array($p.'field_id_'.$id, $legacy_cols, TRUE);
			$in_table = isset($tables[$this->prefix.$cfg['table_prefix'].$id]);
			$out[$id] = array(
				'id'      => $id,
				'name'    => $f[$p.'field_name'],
				'label'   => $f[$p.'field_label'],
				'type'    => $f[$p.'field_type'],
				'storage' => $in_legacy && $in_table ? 'both' : ($in_legacy ? 'legacy' : ($in_table ? 'table' : 'none')),
				'fluid'   => isset($fluid_ids[$id]) || $f[$p.'field_type'] === 'fluid_field',
			);
		}
		return $out;
	}

	protected function names($type, $field_id)
	{
		$cfg = $this->typeConfig($type);
		$p = $cfg['col_prefix'];
		$id = (int) $field_id;
		return array(
			'id'    => $p.'field_id_'.$id,
			'ft'    => $p.'field_ft_'.$id,
			'dt'    => $p.'field_dt_'.$id,
			'fk'    => $cfg['fk'],
			'data'  => $this->prefix.$cfg['data_table'],
			'table' => $this->prefix.$cfg['table_prefix'].$id,
			'flag'  => $p.'legacy_field_data',
			'fields'=> $this->prefix.$cfg['fields_table'],
			'fid'   => $p.'field_id',
		);
	}

	/**
	 * Channel field ids assigned to the given channel names (directly or via field groups).
	 */
	public function channelFieldIds(array $channel_names, $site_id = NULL)
	{
		if (empty($channel_names))
		{
			return array();
		}
		$in = implode(',', array_fill(0, count($channel_names), '?'));
		$params = array_values($channel_names);
		$site = '';
		if ($site_id !== NULL)
		{
			$site = ' AND c.site_id = ?';
			$params[] = (int) $site_id;
		}

		$channels = $this->rows('SELECT channel_id, channel_name, site_id FROM '.$this->t('channels').' c WHERE c.channel_name IN ('.$in.')'.$site, $params);
		$found = array_column($channels, 'channel_name');
		$missing = array_diff($channel_names, $found);
		if ($missing)
		{
			throw new RuntimeException('Channel not found: '.implode(', ', $missing));
		}
		if (count($found) !== count(array_unique($found)))
		{
			throw new RuntimeException('Channel name exists on more than one site; pass a site id.');
		}

		$ids = array_map('intval', array_column($channels, 'channel_id'));
		$in = implode(',', $ids);

		$sql = 'SELECT field_id FROM '.$this->t('channels_channel_fields').' WHERE channel_id IN ('.$in.')
			UNION
			SELECT gf.field_id FROM '.$this->t('channels_channel_field_groups').' cg
			JOIN '.$this->t('channel_field_groups_fields').' gf ON gf.group_id = cg.group_id
			WHERE cg.channel_id IN ('.$in.')';

		$out = array_map('intval', array_column($this->rows($sql), 'field_id'));
		sort($out);
		return $out;
	}

	/**
	 * Groups that fields can be picked by: channel field groups, or category groups.
	 *
	 * @return array [group_id => label]
	 */
	public function groups($type)
	{
		if ($type === 'channels' && $this->tableExists($this->prefix.'field_groups'))
		{
			$short = $this->hasColumn('field_groups', 'short_name') ? 'short_name' : "'' AS short_name"; // short_name: EE 7.3+
			$rows = $this->rows('SELECT group_id, group_name, '.$short.' FROM '.$this->t('field_groups').' ORDER BY group_name');
			$out = array();
			foreach ($rows as $r)
			{
				$out[(int) $r['group_id']] = $r['group_name'].($r['short_name'] !== '' && $r['short_name'] !== NULL ? ' ('.$r['short_name'].')' : '');
			}
			return $out;
		}
		if ($type === 'categories' && $this->tableExists($this->prefix.'category_groups'))
		{
			$rows = $this->rows('SELECT group_id, group_name FROM '.$this->t('category_groups').' ORDER BY group_name');
			return array_column($rows, 'group_name', 'group_id');
		}
		return array();
	}

	/**
	 * Field ids in the given groups (ids, or names / short names).
	 */
	public function groupFieldIds($type, array $groups)
	{
		$groups = array_values(array_filter(array_map('trim', $groups), 'strlen'));
		if ( ! $groups)
		{
			return array();
		}

		$ids = array();
		$names = array();
		foreach ($groups as $g)
		{
			ctype_digit((string) $g) ? $ids[] = (int) $g : $names[] = $g;
		}

		if ($type === 'channels')
		{
			$has_short = $this->hasColumn('field_groups', 'short_name'); // EE 7.3+
			$where = array();
			$params = array();
			if ($ids) { $where[] = 'g.group_id IN ('.implode(',', $ids).')'; }
			if ($names)
			{
				$in = implode(',', array_fill(0, count($names), '?'));
				$where[] = $has_short ? "(g.short_name IN ({$in}) OR g.group_name IN ({$in}))" : "g.group_name IN ({$in})";
				$params = $has_short ? array_merge($names, $names) : $names;
			}
			$found = $this->rows('SELECT g.group_id, g.group_name, '.($has_short ? 'g.short_name' : "'' AS short_name").' FROM '.$this->t('field_groups').' g WHERE '.implode(' OR ', $where), $params);
			$this->checkGroupsFound($groups, $found, array('group_id', 'group_name', 'short_name'));
			if ( ! $found)
			{
				return array();
			}
			$rows = $this->rows('SELECT DISTINCT field_id FROM '.$this->t('channel_field_groups_fields').' WHERE group_id IN ('.implode(',', array_map('intval', array_column($found, 'group_id'))).')');
		}
		elseif ($type === 'categories')
		{
			$where = array();
			$params = array();
			if ($ids) { $where[] = 'group_id IN ('.implode(',', $ids).')'; }
			if ($names)
			{
				$where[] = 'group_name IN ('.implode(',', array_fill(0, count($names), '?')).')';
				$params = $names;
			}
			$found = $this->rows('SELECT group_id, group_name FROM '.$this->t('category_groups').' WHERE '.implode(' OR ', $where), $params);
			$this->checkGroupsFound($groups, $found, array('group_id', 'group_name'));
			if ( ! $found)
			{
				return array();
			}
			$rows = $this->rows('SELECT field_id FROM '.$this->t('category_fields').' WHERE group_id IN ('.implode(',', array_map('intval', array_column($found, 'group_id'))).')');
		}
		else
		{
			throw new InvalidArgumentException('Member fields have no groups.');
		}

		$out = array_map('intval', array_column($rows, 'field_id'));
		sort($out);
		return $out;
	}

	protected function checkGroupsFound(array $asked, array $found, array $keys)
	{
		$known = array();
		foreach ($found as $r)
		{
			foreach ($keys as $k)
			{
				$known[(string) $r[$k]] = TRUE;
			}
		}
		$missing = array_filter($asked, function ($g) use ($known) { return ! isset($known[(string) $g]); });
		if ($missing)
		{
			throw new RuntimeException('Group not found: '.implode(', ', $missing));
		}
	}

	/**
	 * Channels to pick fields by: [channel_name => label].
	 */
	public function channels()
	{
		$out = array();
		foreach ($this->rows('SELECT channel_name, '.($this->hasColumn('channels', 'channel_title') ? 'channel_title' : 'channel_name AS channel_title').' FROM '.$this->t('channels').' ORDER BY channel_title') as $r)
		{
			$out[$r['channel_name']] = $r['channel_title'].' ('.$r['channel_name'].')';
		}
		return $out;
	}

	protected function hasColumn($table, $column)
	{
		return (bool) $this->value(
			'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
			array($this->prefix.$table, $column)
		);
	}

	public function dataTableStats($type)
	{
		$cfg = $this->typeConfig($type);
		return $this->row(
			'SELECT TABLE_ROWS AS rows_estimate, ROUND((DATA_LENGTH + INDEX_LENGTH) / 1048576, 1) AS size_mb, ROW_FORMAT AS row_format, ENGINE AS engine
			 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
			array($this->prefix.$cfg['data_table'])
		);
	}

	// ------------------------------------------------------------------
	// Dry run
	// ------------------------------------------------------------------

	/**
	 * What converting this field would do, without changing anything.
	 *
	 * @return array ok, errors[], warnings[], info[], steps[], counts
	 */
	public function plan($type, $field_id, $direction, $backup = TRUE, $skip_stray = FALSE)
	{
		$n = $this->names($type, $field_id);
		$plan = array(
			'type' => $type, 'field_id' => (int) $field_id, 'direction' => $direction, 'backup' => (bool) $backup,
			'skip_stray' => $skip_stray && $type === 'channels' && $direction === self::TO_TABLE,
			'field' => NULL, 'errors' => array(), 'warnings' => array(), 'info' => array(), 'steps' => array(),
			'rows_to_copy' => 0, 'rebuilds' => 0,
		);

		$field = $this->field($type, $field_id);
		if ( ! $field)
		{
			$plan['errors'][] = 'Field '.(int) $field_id.' does not exist.';
			return $this->finish($plan);
		}
		$p = self::$types[$type]['col_prefix'];
		$plan['field'] = array('id' => (int) $field_id, 'name' => $field[$p.'field_name'], 'label' => $field[$p.'field_label'], 'type' => $field[$p.'field_type']);

		$legacy = $this->columns($n['data'], array($n['id'], $n['ft'], $n['dt']));
		$table_exists = $this->tableExists($n['table']);

		if ($direction === self::TO_TABLE)
		{
			$this->planToTable($plan, $n, $legacy, $table_exists);
		}
		elseif ($direction === self::TO_LEGACY)
		{
			$this->planToLegacy($plan, $n, $legacy, $table_exists, $type, $field);
		}
		else
		{
			$plan['errors'][] = 'Unknown direction.';
		}

		return $this->finish($plan);
	}

	protected function finish(array $plan)
	{
		$plan['ok'] = empty($plan['errors']);
		return $plan;
	}

	protected function planToTable(array &$plan, array $n, array $legacy, $table_exists)
	{
		if ( ! isset($legacy[$n['id']]))
		{
			$plan['errors'][] = "{$n['data']}.{$n['id']} does not exist, so this field is not in legacy storage.";
			return;
		}
		if ( ! isset($legacy[$n['ft']]))
		{
			$plan['errors'][] = "{$n['data']}.{$n['ft']} is missing.";
			return;
		}

		$has = $this->hasDataSql('d', $n['id'], $legacy[$n['id']]['Type']);
		$D = $this->q($n['data']);
		$skip = $plan['skip_stray'];
		$cond = $this->copyCondSql($plan['type'], $plan['field_id'], $n, $legacy[$n['id']], $skip);
		$total = (int) $this->value("SELECT COUNT(*) FROM {$D}");
		$copy = (int) $this->value("SELECT COUNT(*) FROM {$D} d WHERE {$cond}");
		$with_data = (int) $this->value("SELECT COUNT(*) FROM {$D} d WHERE {$cond} AND {$has}");
		$null_ft = (int) $this->value("SELECT COUNT(*) FROM {$D} d WHERE {$cond} AND {$has} AND d.".$this->q($n['ft']).' IS NULL');

		$plan['rows_to_copy'] = $copy;
		if ($skip)
		{
			$full = $this->copyCondSql($plan['type'], $plan['field_id'], $n, $legacy[$n['id']]);
			$full_count = (int) $this->value("SELECT COUNT(*) FROM {$D} d WHERE {$full}");
			$orphans = (int) $this->value("SELECT COUNT(*) FROM {$D} d WHERE {$full} AND NOT EXISTS (SELECT 1 FROM ".$this->t('channel_titles').' ct WHERE ct.`entry_id` = d.`entry_id`)');
			$stray = $full_count - $copy - $orphans;
			$plan['skipped_stray'] = $stray;
			$plan['skipped_orphans'] = $orphans;
			$plan['info'][] = "{$copy} of {$total} rows will be copied ({$with_data} with data, ".($copy - $with_data).' empty rows of entries that use the field); '.($total - $full_count).' empty rows are skipped.';
			if ($stray)
			{
				$plan['info'][] = "{$stray} stray rows (entries whose channel does not use this field) will be skipped".($plan['backup'] ? ' (kept in the clt_ backup).' : '.');
			}
			if ($orphans)
			{
				$plan['info'][] = "{$orphans} orphan rows (no {$this->prefix}channel_titles row) will be skipped".($plan['backup'] ? ' (kept in the clt_ backup).' : '.');
			}
			if ( ! $this->channelsUsingField($plan['field_id']))
			{
				$plan['warnings'][] = 'No channel uses this field, so with skip-stray no rows are copied.';
			}
			if (($stray || $orphans) && ! $plan['backup'])
			{
				$plan['errors'][] = 'Skip-stray needs a backup: the '.($stray + $orphans).' skipped rows would otherwise be lost.';
			}
		}
		else
		{
			$plan['info'][] = "{$copy} of {$total} rows will be copied ({$with_data} with data, ".($copy - $with_data).' empty rows of entries that use the field); '.($total - $copy).' empty rows are skipped.';
			if ($plan['type'] === 'channels')
			{
				$channels = $this->channelsUsingField($plan['field_id']);
				$other = (int) $this->value("SELECT COUNT(*) FROM {$D} d WHERE {$has}".($channels ? ' AND d.`channel_id` NOT IN ('.implode(',', $channels).')' : ''));
				if ($other)
				{
					$plan['warnings'][] = "{$other} rows with data belong to channels that do not use this field (stray data); they are copied too. Use skip-stray to leave them out.";
				}
			}
		}
		foreach ($legacy as $c)
		{
			$plan['info'][] = "Column {$c['Field']}: ".$this->columnDdl($c);
		}
		if ($null_ft)
		{
			$plan['warnings'][] = "{$null_ft} rows have data but a NULL format ({$n['ft']}); they are copied as they are.";
		}

		if ($table_exists)
		{
			$tcols = $this->columns($n['table']);
			foreach (array_keys($legacy) as $col)
			{
				if ( ! isset($tcols[$col]))
				{
					$plan['errors'][] = "{$n['table']} already exists but has no {$col} column.";
				}
			}
			if ( ! isset($tcols[$n['fk']]))
			{
				$plan['errors'][] = "{$n['table']} already exists but has no {$n['fk']} column.";
				return;
			}
			$entry_rows = (int) $this->value('SELECT COUNT(*) FROM '.$this->q($n['table']).' WHERE '.$this->q($n['fk']).' > 0');
			$zero_rows = (int) $this->value('SELECT COUNT(*) FROM '.$this->q($n['table']).' WHERE '.$this->q($n['fk']).' = 0');
			if ($entry_rows)
			{
				$plan['errors'][] = "{$n['table']} already exists and holds {$entry_rows} rows for {$n['fk']} > 0. Resolve that by hand first.";
			}
			$plan['info'][] = "{$n['table']} already exists ({$zero_rows} fluid rows with {$n['fk']} = 0 are left as they are).";
		}
		else
		{
			$plan['steps'][] = "CREATE TABLE {$n['table']} with the same column definitions.";
		}

		$plan['steps'][] = "Copy {$copy} rows into {$n['table']} and verify every value matches.";
		$plan['steps'][] = "Set {$n['flag']} = 'n', clear caches, then copy any rows written during the switch.";
		if ($plan['backup'])
		{
			$plan['steps'][] = 'Back up '.implode(', ', array_keys($legacy))." to a clt_ table.";
		}
		$plan['steps'][] = "DROP the legacy columns from {$n['data']} in one ALTER (rebuilds the table).";
		$plan['rebuilds'] = 1;
	}

	protected function planToLegacy(array &$plan, array $n, array $legacy, $table_exists, $type, array $field)
	{
		if ( ! $table_exists)
		{
			$plan['errors'][] = "{$n['table']} does not exist, so this field is not in table storage.";
			return;
		}
		$p = self::$types[$type]['col_prefix'];
		if ($field[$p.'field_type'] === 'fluid_field')
		{
			$plan['errors'][] = 'Fluid fields cannot be moved to legacy storage.';
			return;
		}
		if ($type === 'channels' && $this->tableExists($this->prefix.'fluid_field_data'))
		{
			$fluid = (int) $this->value('SELECT COUNT(*) FROM '.$this->t('fluid_field_data').' WHERE field_id = ?', array($plan['field_id']));
			if ($fluid)
			{
				$plan['errors'][] = "This field is used inside a Fluid field ({$fluid} fluid rows point at {$n['table']}). Moving it would lose that content.";
				return;
			}
		}

		$tcols = $this->columns($n['table']);
		if ( ! isset($tcols[$n['fk']], $tcols[$n['id']], $tcols[$n['ft']]))
		{
			$plan['errors'][] = "{$n['table']} is missing {$n['fk']}, {$n['id']} or {$n['ft']}.";
			return;
		}
		$cols = array($n['id'] => $tcols[$n['id']], $n['ft'] => $tcols[$n['ft']]);
		if (isset($tcols[$n['dt']]))
		{
			$cols[$n['dt']] = $tcols[$n['dt']];
		}

		$T = $this->q($n['table']);
		$FK = $this->q($n['fk']);
		$rows = (int) $this->value("SELECT COUNT(*) FROM {$T}");
		$zero = (int) $this->value("SELECT COUNT(*) FROM {$T} WHERE {$FK} = 0");
		$dupes = (int) $this->value("SELECT COUNT(*) FROM (SELECT {$FK} FROM {$T} GROUP BY {$FK} HAVING COUNT(*) > 1) x");
		$orphans = (int) $this->value("SELECT COUNT(*) FROM {$T} t LEFT JOIN ".$this->q($n['data'])." d ON d.{$FK} = t.{$FK} WHERE d.{$FK} IS NULL AND t.{$FK} > 0");

		if ($zero)
		{
			$plan['errors'][] = "{$zero} rows have {$n['fk']} = 0 (Fluid data). Moving would lose them.";
		}
		if ($dupes)
		{
			$plan['errors'][] = "{$dupes} {$n['fk']} values have more than one row in {$n['table']}; legacy storage holds one value per {$n['fk']}.";
		}
		if ($orphans)
		{
			$msg = "{$orphans} rows belong to {$n['fk']}s that have no row in {$n['data']} (deleted items). They are not copied";
			if ($plan['backup'])
			{
				$plan['warnings'][] = $msg.' but stay in the backup table.';
			}
			else
			{
				$plan['errors'][] = $msg.' and would be lost; keep a backup to proceed.';
			}
		}

		$plan['rows_to_copy'] = $rows - $orphans - $zero;
		$plan['info'][] = "{$plan['rows_to_copy']} of {$rows} rows will be copied.";

		$reuse = FALSE;
		if ($legacy)
		{
			// leftover legacy columns: reuse only when they are complete and empty
			$missing = array_diff(array_keys($cols), array_keys($legacy));
			$filled = 0;
			foreach ($legacy as $c)
			{
				$filled += (int) $this->value('SELECT COUNT(*) FROM '.$this->q($n['data']).' d WHERE '.$this->hasDataSql('d', $c['Field'], $c['Type']));
			}
			if ($missing || $filled)
			{
				$plan['errors'][] = 'Legacy columns '.implode(', ', array_keys($legacy))." already exist in {$n['data']}".($filled ? " and hold {$filled} values" : '').'. Remove them by hand first.';
				return;
			}
			$reuse = TRUE;
			foreach ($cols as $name => $c)
			{
				if (strcasecmp($legacy[$name]['Type'], $c['Type']) !== 0)
				{
					$plan['warnings'][] = "Existing empty column {$name} is {$legacy[$name]['Type']}, the table's is {$c['Type']}.";
				}
			}
			$plan['info'][] = 'Empty legacy columns already exist and will be reused.';
		}

		foreach ($cols as $c)
		{
			$plan['info'][] = "Column {$c['Field']}: ".$this->columnDdl($c, TRUE);
		}

		if ( ! $reuse)
		{
			$plan['steps'][] = 'ADD '.implode(', ', array_keys($cols))." to {$n['data']} in one ALTER (rebuilds the table).";
			$plan['rebuilds'] = 1;
		}
		$plan['steps'][] = "Copy {$plan['rows_to_copy']} rows into {$n['data']} and verify every value matches.";
		$plan['steps'][] = "Set {$n['flag']} = 'y', clear caches, then copy any rows written during the switch.";
		$plan['steps'][] = $plan['backup'] ? "RENAME {$n['table']} to a clt_ backup table." : "DROP {$n['table']}.";
	}

	// ------------------------------------------------------------------
	// Convert
	// ------------------------------------------------------------------

	/**
	 * Convert one field. Throws RuntimeException if the plan has errors or a step fails;
	 * steps up to the storage flag switch are rolled back on failure.
	 *
	 * @return array plan + log[] + backup_table
	 */
	public function convert($type, $field_id, $direction, $backup = TRUE, $skip_stray = FALSE)
	{
		$plan = $this->plan($type, $field_id, $direction, $backup, $skip_stray);
		if ( ! $plan['ok'])
		{
			throw new RuntimeException(implode(' ', $plan['errors']));
		}

		$this->ensureRegistry();

		$log = array();
		$logger = $this->logger;
		$this->logger = function ($m) use (&$log, $logger) {
			$log[] = $m;
			if ($logger) call_user_func($logger, $m);
		};

		try
		{
			$plan['backup_table'] = $direction === self::TO_TABLE
				? $this->runToTable($type, $field_id, $backup, $plan['skip_stray'])
				: $this->runToLegacy($type, $field_id, $backup);
		}
		catch (Exception $e)
		{
			$this->logger = $logger;
			$plan['log'] = $log;
			throw new RuntimeException($e->getMessage()."\nLog:\n".implode("\n", $log), 0, $e);
		}

		$this->logger = $logger;
		$plan['log'] = $log;
		return $plan;
	}

	protected function runToTable($type, $field_id, $backup, $skip_stray = FALSE)
	{
		$n = $this->names($type, $field_id);
		$D = $this->q($n['data']);
		$T = $this->q($n['table']);
		$FK = $this->q($n['fk']);

		$legacy = $this->columns($n['data'], array($n['id'], $n['ft'], $n['dt']));
		$cols = array_keys($legacy);
		$has = $this->copyCondSql($type, $field_id, $n, $legacy[$n['id']], $skip_stray);

		// 1. target table
		$created = FALSE;
		if ( ! $this->tableExists($n['table']))
		{
			$defs = array(
				$this->q('id').' int(10) unsigned NOT NULL AUTO_INCREMENT',
				$FK.' int(10) unsigned NOT NULL',
			);
			foreach ($legacy as $c)
			{
				$defs[] = $this->q($c['Field']).' '.$this->columnDdl($c);
			}
			$defs[] = 'PRIMARY KEY (`id`)';
			$defs[] = 'KEY '.$FK.' ('.$FK.')';
			$this->exec("CREATE TABLE {$T} (\n  ".implode(",\n  ", $defs)."\n) ENGINE=InnoDB DEFAULT CHARSET={$this->charset} COLLATE={$this->collation}");
			$created = TRUE;
		}

		$col_list = implode(', ', array_map(array($this, 'q'), $cols));
		$d_list = implode(', ', array_map(function ($c) { return 'd.'.$this->q($c); }, $cols));
		$same = implode(' AND ', array_map(function ($c) { return 't.'.$this->q($c).' <=> d.'.$this->q($c); }, $cols));

		$rollback = function () use ($created, $T, $FK) {
			if ($created)
			{
				$this->exec("DROP TABLE {$T}");
			}
			else
			{
				$this->exec("DELETE FROM {$T} WHERE {$FK} > 0");
			}
		};

		// 2. copy + verify
		try
		{
			$this->pdo->beginTransaction();
			$inserted = $this->exec("INSERT INTO {$T} ({$FK}, {$col_list}) SELECT d.{$FK}, {$d_list} FROM {$D} d WHERE {$has}");
			$this->verifyToTable($n, $has, $same, $inserted);
			$this->pdo->commit();
		}
		catch (Exception $e)
		{
			if ($this->pdo->inTransaction()) $this->pdo->rollBack();
			$rollback();
			throw $e;
		}

		// 3. switch storage flag; EE now reads the table
		$this->setFlag($n, $field_id, 'n');
		$this->changed($type, $field_id);

		// 4. catch-up: rows written to legacy columns during the switch
		$caught = $this->exec("INSERT INTO {$T} ({$FK}, {$col_list}) SELECT d.{$FK}, {$d_list} FROM {$D} d LEFT JOIN {$T} t ON t.{$FK} = d.{$FK} WHERE {$has} AND t.{$FK} IS NULL");
		// ...and empty rows in the table whose legacy value was filled in during the switch
		$set_t = implode(', ', array_map(function ($c) { return 't.'.$this->q($c).' = d.'.$this->q($c); }, $cols));
		$caught += $this->exec("UPDATE {$T} t JOIN {$D} d ON d.{$FK} = t.{$FK} SET {$set_t} WHERE t.{$FK} > 0 AND "
			.$this->hasDataSql('d', $n['id'], $legacy[$n['id']]['Type']).' AND '.$this->emptySql('t', $legacy[$n['id']])." AND NOT ({$same})");
		if ($caught)
		{
			$this->log("Catch-up copied {$caught} rows written during the switch.");
		}

		// 5. backup
		$backup_table = NULL;
		if ($backup)
		{
			$backup_table = $this->backupName($n['table']);
			$any = implode(' OR ', array_map(function ($c) { return 'd.'.$this->q($c).' IS NOT NULL'; }, $cols));
			$this->exec('CREATE TABLE '.$this->q($backup_table)." ENGINE=InnoDB AS SELECT d.{$FK}, {$d_list} FROM {$D} d WHERE {$any}");
			$this->exec('ALTER TABLE '.$this->q($backup_table)." ADD PRIMARY KEY ({$FK})");
			$this->register($type, $field_id, self::TO_TABLE, $backup_table, $legacy);
		}

		// 6. drop legacy columns, one ALTER
		$this->exec("ALTER TABLE {$D} ".implode(', ', array_map(function ($c) { return 'DROP COLUMN '.$this->q($c); }, $cols)));
		$this->changed($type, $field_id);

		return $backup_table;
	}

	protected function verifyToTable(array $n, $has, $same, $inserted)
	{
		$D = $this->q($n['data']);
		$T = $this->q($n['table']);
		$FK = $this->q($n['fk']);

		$expected = (int) $this->value("SELECT COUNT(*) FROM {$D} d WHERE {$has}");
		$in_table = (int) $this->value("SELECT COUNT(*) FROM {$T} WHERE {$FK} > 0");
		$mismatch = (int) $this->value("SELECT COUNT(*) FROM {$D} d LEFT JOIN {$T} t ON t.{$FK} = d.{$FK} WHERE {$has} AND (t.{$FK} IS NULL OR NOT ({$same}))");

		$this->log("Verify: expected {$expected}, inserted {$inserted}, in table {$in_table}, mismatched {$mismatch}.");
		if ($expected !== (int) $inserted || $expected !== $in_table || $mismatch !== 0)
		{
			throw new RuntimeException("Verification failed for {$n['table']}: expected {$expected}, inserted {$inserted}, in table {$in_table}, mismatched {$mismatch}. Nothing was dropped.");
		}
	}

	protected function runToLegacy($type, $field_id, $backup)
	{
		$n = $this->names($type, $field_id);
		$D = $this->q($n['data']);
		$T = $this->q($n['table']);
		$FK = $this->q($n['fk']);

		$tcols = $this->columns($n['table']);
		$cols = array_values(array_filter(array($n['id'], $n['ft'], $n['dt']), function ($c) use ($tcols) { return isset($tcols[$c]); }));
		$existing = $this->columns($n['data'], $cols);

		// 1. add legacy columns, one ALTER, always NULL-able (other rows have no value)
		$added = FALSE;
		if ( ! $existing)
		{
			$adds = array();
			foreach ($cols as $c)
			{
				$adds[] = 'ADD COLUMN '.$this->q($c).' '.$this->columnDdl($tcols[$c], TRUE);
			}
			$this->exec("ALTER TABLE {$D} ".implode(', ', $adds));
			$added = TRUE;
		}

		$set = implode(', ', array_map(function ($c) { return 'd.'.$this->q($c).' = t.'.$this->q($c); }, $cols));
		$same = implode(' AND ', array_map(function ($c) { return 't.'.$this->q($c).' <=> d.'.$this->q($c); }, $cols));
		// legacy row still empty (NULL, or the column default such as '' / 0) and different from the table
		$empty = $this->emptySql('d', $tcols[$n['id']])." AND NOT ({$same})";

		$rollback = function () use ($added, $D, $cols) {
			if ($added)
			{
				$this->exec("ALTER TABLE {$D} ".implode(', ', array_map(function ($c) { return 'DROP COLUMN '.$this->q($c); }, $cols)));
			}
			else
			{
				$this->exec("UPDATE {$D} d SET ".implode(', ', array_map(function ($c) { return 'd.'.$this->q($c).' = NULL'; }, $cols)));
			}
		};

		// 2. copy + verify
		try
		{
			$this->pdo->beginTransaction();
			$this->exec("UPDATE {$D} d JOIN {$T} t ON t.{$FK} = d.{$FK} SET {$set} WHERE t.{$FK} > 0");
			$expected = (int) $this->value("SELECT COUNT(*) FROM {$T} t JOIN {$D} d ON d.{$FK} = t.{$FK} WHERE t.{$FK} > 0");
			$mismatch = (int) $this->value("SELECT COUNT(*) FROM {$T} t JOIN {$D} d ON d.{$FK} = t.{$FK} WHERE t.{$FK} > 0 AND NOT ({$same})");
			$this->log("Verify: {$expected} rows matched by {$n['fk']}, mismatched {$mismatch}.");
			if ($mismatch !== 0)
			{
				throw new RuntimeException("Verification failed for {$n['table']}: {$mismatch} of {$expected} rows differ. Nothing was dropped.");
			}
			$this->pdo->commit();
		}
		catch (Exception $e)
		{
			if ($this->pdo->inTransaction()) $this->pdo->rollBack();
			$rollback();
			throw $e;
		}

		// 3. switch storage flag; EE now reads the legacy columns
		$this->setFlag($n, $field_id, 'y');
		$this->changed($type, $field_id);

		// 4. catch-up: rows written to the field table during the switch
		$caught = $this->exec("UPDATE {$D} d JOIN {$T} t ON t.{$FK} = d.{$FK} SET {$set} WHERE t.{$FK} > 0 AND {$empty}");
		if ($caught)
		{
			$this->log("Catch-up copied {$caught} rows written during the switch.");
		}

		// 5. backup (rename, instant) or drop
		$backup_table = NULL;
		if ($backup)
		{
			$backup_table = $this->backupName($n['table']);
			$this->register($type, $field_id, self::TO_LEGACY, $backup_table, array_intersect_key($tcols, array_flip($cols)));
			$this->exec("RENAME TABLE {$T} TO ".$this->q($backup_table));
		}
		else
		{
			$this->exec("DROP TABLE {$T}");
		}
		$this->changed($type, $field_id);

		return $backup_table;
	}

	protected function setFlag(array $n, $field_id, $value)
	{
		if ($value === 'y')
		{
			// before the flip, so EE never sees a legacy field while it skips legacy columns
			$this->syncLegacyConfig($n, TRUE);
		}
		$this->exec(
			'UPDATE '.$this->q($n['fields']).' SET '.$this->q($n['flag']).' = ? WHERE '.$this->q($n['fid']).' = ?',
			array($value, (int) $field_id)
		);
		if ($value === 'n')
		{
			$this->syncLegacyConfig($n, FALSE);
		}
	}

	/**
	 * EE 6.4+ keeps exp_config legacy_<data table> (site 0). When it is 'n', EE ignores
	 * every legacy column: values read back empty and entry saves drop them. Keep it 'y'
	 * while any field of the group is legacy, and 'n' (EE's own optimisation) when none is.
	 */
	public function syncLegacyConfig(array $n, $force_on)
	{
		$config = $this->prefix.'config';
		if ( ! $this->tableExists($config))
		{
			return;
		}
		$key = 'legacy_'.substr($n['data'], strlen($this->prefix));
		$on = $force_on || (int) $this->value(
			'SELECT COUNT(*) FROM '.$this->q($n['fields']).' WHERE '.$this->q($n['flag'])." = 'y'"
		) > 0;
		$value = $on ? 'y' : 'n';

		$current = $this->row('SELECT config_id, value FROM '.$this->q($config).' WHERE site_id = 0 AND `key` = ?', array($key));
		if ( ! $current)
		{
			$this->exec('INSERT INTO '.$this->q($config).' (site_id, `key`, value) VALUES (0, ?, ?)', array($key, $value));
		}
		elseif ($current['value'] !== $value)
		{
			$this->exec('UPDATE '.$this->q($config).' SET value = ? WHERE config_id = ?', array($value, (int) $current['config_id']));
		}
	}

	protected function changed($type, $field_id)
	{
		if ($this->after_change)
		{
			call_user_func($this->after_change, $type, (int) $field_id);
		}
	}

	// ------------------------------------------------------------------
	// Backups
	// ------------------------------------------------------------------

	public function registryTable()
	{
		return $this->prefix.'convert_legacy_tables_backups';
	}

	public function ensureRegistry()
	{
		$this->pdo->exec('CREATE TABLE IF NOT EXISTS '.$this->q($this->registryTable()).' (
			backup_id int(10) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			field_group varchar(20) NOT NULL,
			field_id int(10) unsigned NOT NULL,
			field_name varchar(100) NOT NULL DEFAULT \'\',
			direction varchar(10) NOT NULL,
			backup_table varchar(64) NOT NULL,
			field_row mediumtext NULL,
			column_defs mediumtext NULL,
			row_count int(10) unsigned NOT NULL DEFAULT 0,
			scope mediumtext NULL,
			PRIMARY KEY (backup_id),
			KEY backup_table (backup_table)
		) ENGINE=InnoDB DEFAULT CHARSET='.$this->charset.' COLLATE='.$this->collation);
		// 1.3.0: which channels a tidy covered (registries from 1.2.x lack the column)
		if ( ! $this->columns($this->registryTable(), array('scope')))
		{
			$this->pdo->exec('ALTER TABLE '.$this->q($this->registryTable()).' ADD COLUMN scope mediumtext NULL');
		}
	}

	/**
	 * clt_YYYYmmdd_HHiiss_<field table name>, at most 64 characters, unique.
	 */
	public function backupName($field_table)
	{
		$base = 'clt_'.date('Ymd_His').'_'.$field_table;
		$base = substr($base, 0, 60);
		$name = $base;
		$i = 1;
		while ($this->tableExists($name))
		{
			$name = $base.'_'.$i++;
		}
		return $name;
	}

	protected function register($type, $field_id, $direction, $backup_table, array $column_defs, array $scope = NULL)
	{
		$n = $this->names($type, $field_id);
		$field = $this->field($type, $field_id);
		$p = self::$types[$type]['col_prefix'];
		$count = $direction === self::TO_LEGACY
			? (int) $this->value('SELECT COUNT(*) FROM '.$this->q($n['table']))
			: (int) $this->value('SELECT COUNT(*) FROM '.$this->q($backup_table));

		$this->exec(
			'INSERT INTO '.$this->q($this->registryTable()).' (created_at, field_group, field_id, field_name, direction, backup_table, field_row, column_defs, row_count, scope) VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?)',
			array($type, (int) $field_id, (string) $field[$p.'field_name'], $direction, $backup_table, json_encode($field), json_encode($column_defs), $count, $scope === NULL ? NULL : json_encode($scope))
		);
	}

	/**
	 * Registered backups (with whether the table still exists), plus clt_ tables nobody registered.
	 */
	public function backups()
	{
		$this->ensureRegistry();
		$list = $this->rows('SELECT * FROM '.$this->q($this->registryTable()).' ORDER BY backup_id DESC');
		$known = array();
		foreach ($list as &$b)
		{
			$b['exists'] = $this->tableExists($b['backup_table']);
			$known[$b['backup_table']] = TRUE;
		}
		unset($b);

		$unregistered = array();
		foreach ($this->rows("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'clt\\_%' AND TABLE_TYPE = 'BASE TABLE'") as $r)
		{
			if ( ! isset($known[$r['TABLE_NAME']]))
			{
				$unregistered[] = $r['TABLE_NAME'];
			}
		}

		return array('backups' => $list, 'unregistered' => $unregistered);
	}

	public function backup($backup_id)
	{
		$this->ensureRegistry();
		return $this->row('SELECT * FROM '.$this->q($this->registryTable()).' WHERE backup_id = ?', array((int) $backup_id));
	}

	public function dropBackup($backup_id)
	{
		$b = $this->backup($backup_id);
		if ( ! $b)
		{
			throw new RuntimeException('Backup not found.');
		}
		if ($this->tableExists($b['backup_table']))
		{
			$this->exec('DROP TABLE '.$this->q($b['backup_table']));
		}
		$this->exec('DELETE FROM '.$this->q($this->registryTable()).' WHERE backup_id = ?', array((int) $backup_id));
	}

	public function dropUnregistered($table)
	{
		$list = $this->backups();
		if ( ! in_array($table, $list['unregistered'], TRUE))
		{
			throw new RuntimeException('Not an unregistered clt_ backup table.');
		}
		$this->exec('DROP TABLE '.$this->q($table));
	}

	/**
	 * What restoring a backup would do. 'changed' counts rows edited since the backup;
	 * restoring discards those edits.
	 */
	public function restorePlan($backup_id)
	{
		$b = $this->backup($backup_id);
		$plan = array('backup' => $b, 'errors' => array(), 'warnings' => array(), 'steps' => array(), 'changed' => 0);
		if ( ! $b)
		{
			$plan['errors'][] = 'Backup not found.';
			return $this->finish($plan);
		}
		if ( ! $this->tableExists($b['backup_table']))
		{
			$plan['errors'][] = "Backup table {$b['backup_table']} no longer exists.";
			return $this->finish($plan);
		}

		$type = $b['field_group'];
		$n = $this->names($type, $b['field_id']);
		$defs = json_decode($b['column_defs'], TRUE);
		$cols = array_keys($defs);
		$D = $this->q($n['data']);
		$T = $this->q($n['table']);
		$B = $this->q($b['backup_table']);
		$FK = $this->q($n['fk']);

		if ( ! $this->field($type, $b['field_id']))
		{
			$plan['errors'][] = 'The field no longer exists.';
			return $this->finish($plan);
		}
		if ($b['direction'] === self::TIDY)
		{
			return $this->tidyRestorePlan($b, $plan);
		}

		$legacy = $this->columns($n['data'], $cols);
		$table_exists = $this->tableExists($n['table']);

		if ($b['direction'] === self::TO_LEGACY)
		{
			// field was moved table -> legacy; restore = put the table back
			if ($table_exists || count($legacy) !== count($cols))
			{
				$plan['errors'][] = 'The field is not in legacy storage any more (or its table exists again); restore would not be safe.';
				return $this->finish($plan);
			}
			$same = implode(' AND ', array_map(function ($c) { return 'b.'.$this->q($c).' <=> d.'.$this->q($c); }, $cols));
			$any_d = implode(' OR ', array_map(function ($c) { return 'd.'.$this->q($c).' IS NOT NULL'; }, $cols));
			$plan['changed'] = (int) $this->value("SELECT COUNT(*) FROM {$D} d LEFT JOIN {$B} b ON b.{$FK} = d.{$FK} WHERE (b.{$FK} IS NOT NULL OR {$any_d}) AND NOT ({$same})");
			$plan['steps'][] = "RENAME {$b['backup_table']} back to {$n['table']}.";
			$plan['steps'][] = "Set {$n['flag']} = 'n' and clear caches.";
			$plan['steps'][] = "DROP ".implode(', ', $cols)." from {$n['data']} in one ALTER.";
		}
		else
		{
			// field was moved legacy -> table; restore = put the legacy columns back
			if ( ! $table_exists || $legacy)
			{
				$plan['errors'][] = 'The field is not in table storage any more (or its legacy columns exist again); restore would not be safe.';
				return $this->finish($plan);
			}
			$zero = (int) $this->value("SELECT COUNT(*) FROM {$T} WHERE {$FK} = 0");
			if ($zero)
			{
				$plan['errors'][] = "{$n['table']} has {$zero} Fluid rows ({$n['fk']} = 0), so it cannot be dropped.";
				return $this->finish($plan);
			}
			$same = implode(' AND ', array_map(function ($c) { return 'b.'.$this->q($c).' <=> t.'.$this->q($c); }, $cols));
			$has_b = $this->hasDataSql('b', $n['id'], $defs[$n['id']]['Type']);
			$plan['changed'] =
				(int) $this->value("SELECT COUNT(*) FROM {$T} t LEFT JOIN {$B} b ON b.{$FK} = t.{$FK} WHERE b.{$FK} IS NULL OR NOT ({$same})")
				+ (int) $this->value("SELECT COUNT(*) FROM {$B} b LEFT JOIN {$T} t ON t.{$FK} = b.{$FK} WHERE {$has_b} AND t.{$FK} IS NULL");
			$plan['steps'][] = 'ADD '.implode(', ', $cols)." back to {$n['data']} in one ALTER and fill them from the backup.";
			$plan['steps'][] = "Set {$n['flag']} = 'y' and clear caches.";
			$plan['steps'][] = "DROP {$n['table']} and the backup table.";
		}

		if ($plan['changed'])
		{
			$plan['warnings'][] = "{$plan['changed']} rows changed since this backup was taken. Restoring discards those changes. To keep them, convert the field back instead.";
		}
		return $this->finish($plan);
	}

	public function restore($backup_id, $force = FALSE)
	{
		$plan = $this->restorePlan($backup_id);
		if ( ! $plan['ok'])
		{
			throw new RuntimeException(implode(' ', $plan['errors']));
		}
		if ($plan['changed'] && ! $force)
		{
			throw new RuntimeException($plan['warnings'][0].' Confirm to restore anyway.');
		}

		$b = $plan['backup'];
		if ($b['direction'] === self::TIDY)
		{
			return $this->tidyRestore($b, $plan);
		}
		$type = $b['field_group'];
		$field_id = (int) $b['field_id'];
		$n = $this->names($type, $field_id);
		$defs = json_decode($b['column_defs'], TRUE);
		$cols = array_keys($defs);
		$D = $this->q($n['data']);
		$T = $this->q($n['table']);
		$B = $this->q($b['backup_table']);
		$FK = $this->q($n['fk']);

		if ($b['direction'] === self::TO_LEGACY)
		{
			$this->exec("RENAME TABLE {$B} TO {$T}");
			$this->setFlag($n, $field_id, 'n');
			$this->changed($type, $field_id);
			$this->exec("ALTER TABLE {$D} ".implode(', ', array_map(function ($c) { return 'DROP COLUMN '.$this->q($c); }, $cols)));
		}
		else
		{
			$adds = array();
			foreach ($defs as $c)
			{
				$adds[] = 'ADD COLUMN '.$this->q($c['Field']).' '.$this->columnDdl($c);
			}
			$this->exec("ALTER TABLE {$D} ".implode(', ', $adds));
			$set = implode(', ', array_map(function ($c) { return 'd.'.$this->q($c).' = b.'.$this->q($c); }, $cols));
			$this->exec("UPDATE {$D} d JOIN {$B} b ON b.{$FK} = d.{$FK} SET {$set}");
			$same = implode(' AND ', array_map(function ($c) { return 'b.'.$this->q($c).' <=> d.'.$this->q($c); }, $cols));
			$mismatch = (int) $this->value("SELECT COUNT(*) FROM {$B} b JOIN {$D} d ON d.{$FK} = b.{$FK} WHERE NOT ({$same})");
			if ($mismatch)
			{
				throw new RuntimeException("Restore verification failed: {$mismatch} rows differ. The field table and backup were left in place.");
			}
			$this->setFlag($n, $field_id, 'y');
			$this->changed($type, $field_id);
			$this->exec("DROP TABLE {$T}");
			$this->exec("DROP TABLE {$B}");
		}

		$this->exec('DELETE FROM '.$this->q($this->registryTable()).' WHERE backup_id = ?', array((int) $backup_id));
		$this->changed($type, $field_id);
		return $plan;
	}
}
