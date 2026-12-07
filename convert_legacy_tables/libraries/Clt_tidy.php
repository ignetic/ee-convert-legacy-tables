<?php

/**
 * Convert Legacy Tables: stray-row tidy (used by Clt_converter)
 *
 * A stray row is a row in exp_channel_data_field_N (entry_id > 0) for an entry whose
 * channel does not use field N, directly or through a field group. EE never reads it.
 * Orphan rows belong to entries that no longer exist in exp_channel_titles.
 *
 * strayReport() only reads. tidy() deletes the chosen (field, channel) pairs, always
 * after copying exactly those rows into a registered clt_ backup; restoring the backup
 * puts them back by their original id.
 *
 * v1 tidies plain field types in their own table only. Fields that keep data in other
 * tables (Grid, Relationships, Fluid, ...) and legacy columns are reported, never tidied.
 *
 * @package convert_legacy_tables
 */
trait Clt_tidy
{
	/** Field types whose real data lives in other tables: report only. */
	public static $side_table_types = array(
		'grid', 'file_grid', 'relationship', 'fluid_field',
		'matrix', 'playa', 'assets', 'bloqs', 'cartthrob_order_items',
	);

	/**
	 * Stray and orphan rows per field and channel. Read only.
	 *
	 * @param array|null $field_ids channel field ids, or NULL for every field
	 * @param bool       $all       also list fields that have no stray rows
	 * @param bool       $samples   include up to 3 sample values per pair (FALSE: samples are empty arrays)
	 * @return array field_id => [id, name, label, type, storage, using[], eligible, reasons[],
	 *         pairs[channel_id|'orphans' => [channel_id, channel, site_id, rows, real, samples[]]], rows, real]
	 */
	public function strayReport(array $field_ids = NULL, $all = FALSE, $samples = TRUE)
	{
		$fields = $this->fields('channels');
		$channels = $this->channelNames();
		$this->channel_sites = $this->channelSites();
		$assign_ok = $this->assignmentTablesExist();
		$out = array();

		foreach ($fields as $id => $f)
		{
			if ($field_ids !== NULL && ! in_array($id, array_map('intval', $field_ids), TRUE))
			{
				continue;
			}
			$r = array(
				'id' => $id, 'name' => $f['name'], 'label' => $f['label'], 'type' => $f['type'], 'storage' => $f['storage'],
				'using' => $this->channelsUsingField($id), 'eligible' => FALSE, 'reasons' => $this->tidyReasons($f, $assign_ok),
				'pairs' => array(), 'rows' => 0, 'real' => 0,
			);
			$r['eligible'] = ! $r['reasons'];

			if ($assign_ok && ($f['storage'] === 'table' || $f['storage'] === 'both'))
			{
				$r['pairs'] = $this->strayPairsTable($id, $r['using'], $channels, $samples);
			}
			elseif ($assign_ok && $f['storage'] === 'legacy')
			{
				$r['pairs'] = $this->strayPairsLegacy($id, $r['using'], $channels, $samples);
			}
			foreach ($r['pairs'] as $p)
			{
				$r['rows'] += $p['rows'];
				$r['real'] += $p['real'];
			}
			if ($r['pairs'] || $all)
			{
				$out[$id] = $r;
			}
		}
		return $out;
	}

	/**
	 * Why a field can't be tidied (empty array: it can).
	 */
	protected function tidyReasons(array $f, $assign_ok = TRUE)
	{
		$reasons = array();
		if ( ! $assign_ok)
		{
			$reasons[] = 'The channel/field group assignment tables are missing, so stray rows cannot be told apart.';
		}
		if ($f['storage'] === 'legacy')
		{
			$reasons[] = 'Legacy storage: stray values are columns of exp_channel_data and are not tidied.';
		}
		elseif ($f['storage'] === 'both')
		{
			$reasons[] = 'The field has both legacy columns and its own table; resolve that first.';
		}
		elseif ($f['storage'] === 'none')
		{
			$reasons[] = 'The field has no storage.';
		}
		if (in_array($f['type'], self::$side_table_types, TRUE))
		{
			$reasons[] = "Field type {$f['type']} keeps its data in other tables; report only.";
		}
		if ($f['fluid'] && $f['type'] !== 'fluid_field')
		{
			$reasons[] = 'Used inside a Fluid field; report only.';
		}
		if ($this->tableExists($this->prefix.'channel_grid_field_'.$f['id']))
		{
			$reasons[] = "Has a Grid table ({$this->prefix}channel_grid_field_{$f['id']}); report only.";
		}
		if ($this->tableExists($this->prefix.'relationships') && $this->hasColumn('relationships', 'field_id')
			&& $this->value('SELECT 1 FROM '.$this->t('relationships').' WHERE field_id = ? LIMIT 1', array((int) $f['id'])))
		{
			$reasons[] = "Has rows in {$this->prefix}relationships; report only.";
		}
		return array_values(array_unique($reasons));
	}

	protected function assignmentTablesExist()
	{
		foreach (array('channels_channel_fields', 'channels_channel_field_groups', 'channel_field_groups_fields', 'channel_titles') as $t)
		{
			if ( ! $this->tableExists($this->prefix.$t))
			{
				return FALSE;
			}
		}
		return TRUE;
	}

	/**
	 * Channel ids for channel names (a name on several sites gives every match).
	 */
	public function channelIdsByName(array $names)
	{
		$ids = array();
		$all = $this->channelNames();
		foreach ($names as $name)
		{
			$name = trim($name);
			$found = array_keys($all, $name, TRUE);
			if ( ! $found)
			{
				throw new InvalidArgumentException("Unknown channel: {$name}");
			}
			$ids = array_merge($ids, $found);
		}
		return array_values(array_unique($ids));
	}

	/** @var array channel_id => site_id, filled by strayReport() */
	protected $channel_sites = array();

	protected function channelSites()
	{
		$out = array();
		foreach ($this->rows('SELECT channel_id, site_id FROM '.$this->t('channels')) as $r)
		{
			$out[(int) $r['channel_id']] = (int) $r['site_id'];
		}
		return $out;
	}

	protected function siteOf($channel_id)
	{
		return $channel_id !== NULL && isset($this->channel_sites[$channel_id]) ? $this->channel_sites[$channel_id] : NULL;
	}

	public function channelNames()
	{
		$out = array();
		foreach ($this->rows('SELECT channel_id, channel_name FROM '.$this->t('channels')) as $r)
		{
			$out[(int) $r['channel_id']] = $r['channel_name'];
		}
		return $out;
	}

	/**
	 * SQL (aliases t = field table, ct = LEFT JOINed channel_titles) for stray rows.
	 *
	 * @param array|null $channel_ids only stray rows in these channels (NULL: every channel not using the field)
	 */
	protected function strayCondSql($field_id, array $using, array $channel_ids = NULL, $orphans = TRUE, $empty_only = FALSE, array $id_col = NULL)
	{
		$parts = array('t.`entry_id` > 0');
		if ($this->tableExists($this->prefix.'fluid_field_data'))
		{
			$parts[] = 'NOT EXISTS (SELECT 1 FROM '.$this->t('fluid_field_data').' ff WHERE ff.`field_id` = '.(int) $field_id.' AND ff.`field_data_id` = t.`id`)';
		}
		$which = array();
		if ($channel_ids === NULL)
		{
			$which[] = $using ? '(ct.`entry_id` IS NOT NULL AND ct.`channel_id` NOT IN ('.implode(',', $using).'))' : 'ct.`entry_id` IS NOT NULL';
		}
		else
		{
			$channel_ids = array_values(array_diff(array_map('intval', $channel_ids), $using));
			if ($channel_ids)
			{
				$which[] = 'ct.`channel_id` IN ('.implode(',', $channel_ids).')';
			}
		}
		if ($orphans)
		{
			$which[] = 'ct.`entry_id` IS NULL';
		}
		$parts[] = $which ? '('.implode(' OR ', $which).')' : '(1 = 0)';
		if ($empty_only && $id_col)
		{
			$parts[] = $this->emptySql('t', $id_col);
		}
		return implode(' AND ', $parts);
	}

	protected function strayPairsTable($field_id, array $using, array $channels, $with_samples = TRUE)
	{
		$n = $this->names('channels', $field_id);
		$cols = $this->columns($n['table']);
		if ( ! isset($cols[$n['id']], $cols['entry_id'], $cols['id']))
		{
			return array();
		}
		$T = $this->q($n['table']);
		$CT = $this->t('channel_titles');
		$col = 't.'.$this->q($n['id']);
		$empty = $this->emptySql('t', $cols[$n['id']]);
		$cond = $this->strayCondSql($field_id, $using);

		$pairs = array();
		foreach ($this->rows("SELECT ct.channel_id, COUNT(*) AS n, SUM(CASE WHEN {$empty} THEN 0 ELSE 1 END) AS r
			FROM {$T} t LEFT JOIN {$CT} ct ON ct.entry_id = t.entry_id WHERE {$cond} GROUP BY ct.channel_id ORDER BY ct.channel_id") as $row)
		{
			$cid = $row['channel_id'] === NULL ? NULL : (int) $row['channel_id'];
			$where = $cid === NULL ? 'ct.entry_id IS NULL' : 'ct.channel_id = '.$cid;
			$samples = ($with_samples && $row['r']) ? array_column($this->rows("SELECT DISTINCT LEFT({$col}, 60) AS v FROM {$T} t LEFT JOIN {$CT} ct ON ct.entry_id = t.entry_id
				WHERE {$cond} AND {$where} AND NOT {$empty} LIMIT 3"), 'v') : array();
			$pairs[$cid === NULL ? 'orphans' : $cid] = array(
				'channel_id' => $cid,
				'channel' => $cid === NULL ? NULL : (isset($channels[$cid]) ? $channels[$cid] : '#'.$cid),
				'site_id' => $this->siteOf($cid),
				'rows' => (int) $row['n'],
				'real' => (int) $row['r'],
				'samples' => $samples,
			);
		}
		return $pairs;
	}

	/**
	 * Legacy columns: report rows with a value other than empty/default only (every entry has the column).
	 */
	protected function strayPairsLegacy($field_id, array $using, array $channels, $with_samples = TRUE)
	{
		$n = $this->names('channels', $field_id);
		$cols = $this->columns($n['data'], array($n['id']));
		if ( ! isset($cols[$n['id']]))
		{
			return array();
		}
		$D = $this->q($n['data']);
		$CT = $this->t('channel_titles');
		$col = 'd.'.$this->q($n['id']);
		$real = 'NOT '.$this->emptySql('d', $cols[$n['id']]);
		$which = $using ? '(ct.entry_id IS NULL OR ct.channel_id NOT IN ('.implode(',', $using).'))' : '1 = 1';

		$pairs = array();
		foreach ($this->rows("SELECT ct.channel_id, COUNT(*) AS n FROM {$D} d LEFT JOIN {$CT} ct ON ct.entry_id = d.entry_id
			WHERE {$which} AND {$real} GROUP BY ct.channel_id ORDER BY ct.channel_id") as $row)
		{
			$cid = $row['channel_id'] === NULL ? NULL : (int) $row['channel_id'];
			$where = $cid === NULL ? 'ct.entry_id IS NULL' : 'ct.channel_id = '.$cid;
			$pairs[$cid === NULL ? 'orphans' : $cid] = array(
				'channel_id' => $cid,
				'channel' => $cid === NULL ? NULL : (isset($channels[$cid]) ? $channels[$cid] : '#'.$cid),
				'site_id' => $this->siteOf($cid),
				'rows' => (int) $row['n'],
				'real' => (int) $row['n'],
				'samples' => ! $with_samples ? array() : array_column($this->rows("SELECT DISTINCT LEFT({$col}, 60) AS v FROM {$D} d LEFT JOIN {$CT} ct ON ct.entry_id = d.entry_id
					WHERE {$which} AND {$real} AND {$where} LIMIT 3"), 'v'),
			);
		}
		return $pairs;
	}

	/**
	 * Dry run for tidying one field.
	 *
	 * @param array|null $channel_ids stray channels to tidy (NULL: every stray channel)
	 * @param bool       $orphans     also tidy rows of entries that no longer exist
	 * @param bool       $empty_only  leave rows with real content alone
	 */
	public function tidyPlan($field_id, array $channel_ids = NULL, $orphans = FALSE, $empty_only = FALSE)
	{
		$field_id = (int) $field_id;
		$plan = array(
			'type' => 'channels', 'field_id' => $field_id, 'direction' => self::TIDY, 'field' => NULL,
			'channel_ids' => $channel_ids === NULL ? NULL : array_values(array_unique(array_map('intval', $channel_ids))),
			'orphans' => (bool) $orphans, 'empty_only' => (bool) $empty_only,
			'errors' => array(), 'warnings' => array(), 'info' => array(), 'steps' => array(),
			'rows' => 0, 'real' => 0,
		);

		$report = $this->strayReport(array($field_id), TRUE);
		if ( ! isset($report[$field_id]))
		{
			$plan['errors'][] = "Field {$field_id} does not exist.";
			return $this->finish($plan);
		}
		$r = $report[$field_id];
		$plan['field'] = array('id' => $field_id, 'name' => $r['name'], 'label' => $r['label'], 'type' => $r['type']);
		foreach ($r['reasons'] as $m)
		{
			$plan['errors'][] = $m;
		}
		if ($plan['errors'])
		{
			return $this->finish($plan);
		}

		if ($plan['channel_ids'] !== NULL)
		{
			$names = $this->channelNames();
			foreach ($plan['channel_ids'] as $cid)
			{
				if (in_array($cid, $r['using'], TRUE))
				{
					$plan['errors'][] = 'Channel '.(isset($names[$cid]) ? $names[$cid] : '#'.$cid).' uses this field; its rows are not stray.';
				}
			}
		}
		if ($plan['errors'])
		{
			return $this->finish($plan);
		}

		foreach ($r['pairs'] as $key => $p)
		{
			$picked = $key === 'orphans' ? $plan['orphans'] : ($plan['channel_ids'] === NULL || in_array($p['channel_id'], $plan['channel_ids'], TRUE));
			if ( ! $picked)
			{
				continue;
			}
			$rows = $plan['empty_only'] ? $p['rows'] - $p['real'] : $p['rows'];
			$real = $plan['empty_only'] ? 0 : $p['real'];
			if ( ! $rows)
			{
				continue;
			}
			$plan['rows'] += $rows;
			$plan['real'] += $real;
			$plan['info'][] = ($key === 'orphans' ? 'Orphan rows (entry no longer exists)' : "Channel {$p['channel']}")
				.": {$rows} rows".($real ? ", {$real} with real content (e.g. ".implode(', ', array_map(function ($v) { return '"'.$v.'"'; }, $p['samples'])).')' : ', all empty/default');
		}

		$n = $this->names('channels', $field_id);
		if ( ! $plan['rows'])
		{
			$plan['errors'][] = 'No stray rows match.';
			return $this->finish($plan);
		}
		if ($plan['real'])
		{
			$plan['warnings'][] = "{$plan['real']} of these rows hold real content. If the field was only taken off a channel for now, putting it back would normally show those values again; after the tidy only a restore brings them back.";
		}
		$plan['steps'][] = "Copy the {$plan['rows']} rows into a clt_ backup table.";
		$plan['steps'][] = "Delete exactly those rows from {$n['table']} (only if unchanged since the copy) and check the count.";
		$plan['steps'][] = 'Clear caches. Restore under Backups (or clt:backups --restore) puts the rows back by their original id.';
		return $this->finish($plan);
	}

	/**
	 * Back up, then delete the stray rows the plan picks. Always keeps a backup.
	 *
	 * @return array plan + backup_table, deleted, log[]
	 */
	public function tidy($field_id, array $channel_ids = NULL, $orphans = FALSE, $empty_only = FALSE)
	{
		$plan = $this->tidyPlan($field_id, $channel_ids, $orphans, $empty_only);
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
			$field_id = (int) $field_id;
			$n = $this->names('channels', $field_id);
			$T = $this->q($n['table']);
			$CT = $this->t('channel_titles');
			$cols = $this->columns($n['table']);
			$cond = $this->strayCondSql($field_id, $this->channelsUsingField($field_id), $plan['channel_ids'], $plan['orphans'], $plan['empty_only'], $cols[$n['id']]);

			$backup_table = $this->backupName($n['table']);
			$B = $this->q($backup_table);
			$this->exec("CREATE TABLE {$B} ENGINE=InnoDB AS SELECT t.* FROM {$T} t LEFT JOIN {$CT} ct ON ct.entry_id = t.entry_id WHERE {$cond}");
			$this->exec("ALTER TABLE {$B} ADD PRIMARY KEY (`id`)");
			$copied = (int) $this->value("SELECT COUNT(*) FROM {$B}");
			if ( ! $copied)
			{
				$this->exec("DROP TABLE {$B}");
				throw new RuntimeException('No stray rows match any more; nothing was deleted.');
			}
			$this->register('channels', $field_id, self::TIDY, $backup_table, $cols, array(
				'channel_ids' => $plan['channel_ids'], 'orphans' => $plan['orphans'], 'empty_only' => $plan['empty_only'],
			));
			$backup_id = (int) $this->pdo->lastInsertId();

			$same = implode(' AND ', array_map(function ($c) { return 't.'.$this->q($c).' <=> b.'.$this->q($c); }, array_keys($cols)));
			try
			{
				$this->pdo->beginTransaction();
				$deleted = $this->exec("DELETE t FROM {$T} t JOIN {$B} b ON b.`id` = t.`id` AND {$same}");
				$this->log("Tidy: copied {$copied}, deleted {$deleted}.");
				if ($deleted !== $copied)
				{
					throw new RuntimeException("Tidy check failed for {$n['table']}: copied {$copied} rows but {$deleted} still matched (rows changed meanwhile). Nothing was deleted; try again.");
				}
				$this->pdo->commit();
			}
			catch (Exception $e)
			{
				if ($this->pdo->inTransaction()) $this->pdo->rollBack();
				$this->exec('DELETE FROM '.$this->q($this->registryTable()).' WHERE backup_id = ?', array($backup_id));
				$this->exec("DROP TABLE {$B}");
				throw $e;
			}
			$this->changed('channels', $field_id);
		}
		catch (Exception $e)
		{
			$this->logger = $logger;
			throw new RuntimeException($e->getMessage()."\nLog:\n".implode("\n", $log), 0, $e);
		}

		$this->logger = $logger;
		$plan['backup_table'] = $backup_table;
		$plan['deleted'] = $deleted;
		$plan['log'] = $log;
		return $plan;
	}

	/**
	 * Restoring a tidy backup: rows go back by their original id. A row is skipped when
	 * its id is taken or its entry has a row for this field again.
	 */
	protected function tidyRestorePlan(array $b, array $plan)
	{
		$n = $this->names($b['field_group'], $b['field_id']);
		if ( ! $this->tableExists($n['table']))
		{
			$plan['errors'][] = "{$n['table']} no longer exists (the field was moved to legacy storage or deleted); move it back to its own table first.";
			return $this->finish($plan);
		}
		$cols = array_keys(json_decode($b['column_defs'], TRUE));
		$tcols = $this->columns($n['table']);
		$bcols = $this->columns($b['backup_table']);
		foreach ($cols as $c)
		{
			if ( ! isset($tcols[$c]) || ! isset($bcols[$c]))
			{
				$plan['errors'][] = "Column {$c} is missing from ".( ! isset($tcols[$c]) ? $n['table'] : $b['backup_table']).'.';
			}
		}
		if ($plan['errors'])
		{
			return $this->finish($plan);
		}
		$T = $this->q($n['table']);
		$B = $this->q($b['backup_table']);
		$total = (int) $this->value("SELECT COUNT(*) FROM {$B}");
		$plan['skipped'] = (int) $this->value("SELECT COUNT(*) FROM {$B} b WHERE EXISTS (SELECT 1 FROM {$T} t WHERE t.`id` = b.`id` OR t.`entry_id` = b.`entry_id`)");
		$plan['steps'][] = 'Insert '.($total - $plan['skipped'])." of {$total} rows back into {$n['table']} with their original ids.";
		if ($plan['skipped'])
		{
			$plan['warnings'][] = "{$plan['skipped']} rows are skipped: their entry has a row for this field again (or the id is taken). They stay in the backup.";
		}
		$plan['steps'][] = 'Remove the restored rows from the backup; drop the backup once it is empty.';
		return $this->finish($plan);
	}

	protected function tidyRestore(array $b, array $plan)
	{
		$n = $this->names($b['field_group'], $b['field_id']);
		$cols = array_keys(json_decode($b['column_defs'], TRUE));
		$T = $this->q($n['table']);
		$B = $this->q($b['backup_table']);
		$list = implode(', ', array_map(array($this, 'q'), $cols));
		$b_list = implode(', ', array_map(function ($c) { return 'b.'.$this->q($c); }, $cols));

		$this->pdo->beginTransaction();
		try
		{
			$this->exec("INSERT INTO {$T} ({$list}) SELECT {$b_list} FROM {$B} b WHERE NOT EXISTS (SELECT 1 FROM {$T} t WHERE t.`id` = b.`id` OR t.`entry_id` = b.`entry_id`)");
			$same = implode(' AND ', array_map(function ($c) { return 't.'.$this->q($c).' <=> b.'.$this->q($c); }, $cols));
			$this->exec("DELETE b FROM {$B} b JOIN {$T} t ON t.`id` = b.`id` AND {$same}");
			$this->pdo->commit();
		}
		catch (Exception $e)
		{
			if ($this->pdo->inTransaction()) $this->pdo->rollBack();
			throw $e;
		}

		$left = (int) $this->value("SELECT COUNT(*) FROM {$B}");
		if ($left)
		{
			$this->exec('UPDATE '.$this->q($this->registryTable()).' SET row_count = ? WHERE backup_id = ?', array($left, (int) $b['backup_id']));
		}
		else
		{
			$this->exec("DROP TABLE {$B}");
			$this->exec('DELETE FROM '.$this->q($this->registryTable()).' WHERE backup_id = ?', array((int) $b['backup_id']));
		}
		$plan['left_in_backup'] = $left;
		$this->changed($b['field_group'], (int) $b['field_id']);
		return $plan;
	}
}
