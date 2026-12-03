<?php

/**
 * Convert Legacy Tables: reporting views
 *
 * One row per entry for one or more channels, with every custom field as a named column,
 * whether the field is stored in legacy columns or its own table. Plain SQL can then read
 * e.g. `SELECT order_total FROM v_orders` without caring how EE stores each field.
 *
 * Views are registered, and refresh() rebuilds them all after any storage change (a view
 * that names a dropped column stops working).
 *
 * @package convert_legacy_tables
 */
class Clt_views
{
	/** @var Clt_converter */
	protected $clt;
	/** @var PDO */
	protected $pdo;

	protected static $base_columns = array('entry_id', 'site_id', 'channel_id', 'author_id', 'title', 'url_title', 'status', 'entry_date', 'edit_date', 'expiration_date');

	public function __construct(Clt_converter $clt, PDO $pdo)
	{
		$this->clt = $clt;
		$this->pdo = $pdo;
	}

	public function registryTable()
	{
		return $this->clt->prefix().'convert_legacy_tables_views';
	}

	public function ensureRegistry()
	{
		$this->pdo->exec('CREATE TABLE IF NOT EXISTS '.$this->clt->q($this->registryTable()).' (
			view_name varchar(64) NOT NULL,
			channel_names varchar(255) NOT NULL,
			site_id int(10) unsigned NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY (view_name)
		) ENGINE=InnoDB');
	}

	public static function validName($name)
	{
		return (bool) preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $name);
	}

	/**
	 * CREATE OR REPLACE VIEW statement for the channels.
	 */
	public function sql($view_name, array $channel_names, $site_id = NULL)
	{
		if ( ! self::validName($view_name))
		{
			throw new InvalidArgumentException('View name may use letters, digits and _ only (max 64).');
		}
		$prefix = $this->clt->prefix();
		if ($prefix !== '' && strpos($view_name, $prefix) === 0)
		{
			throw new InvalidArgumentException("Keep the view out of the {$prefix} namespace (EE and orphan checks treat {$prefix} tables as its own).");
		}

		$q = array($this->clt, 'q');
		$field_ids = $this->clt->channelFieldIds($channel_names, $site_id);
		$fields = $this->clt->fields('channels');
		$legacy_cols = array_keys($this->clt->columns($prefix.'channel_data'));

		$in = implode(',', array_fill(0, count($channel_names), '?'));
		$params = array_values($channel_names);
		$site = '';
		if ($site_id !== NULL)
		{
			$site = ' AND site_id = ?';
			$params[] = (int) $site_id;
		}
		$st = $this->pdo->prepare('SELECT channel_id FROM '.$this->clt->t('channels').' WHERE channel_name IN ('.$in.')'.$site);
		$st->execute($params);
		$channel_ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

		$select = array();
		foreach (self::$base_columns as $c)
		{
			$select[] = 't.'.$q($c);
		}

		$used = array_flip(self::$base_columns);
		foreach ($field_ids as $id)
		{
			if ( ! isset($fields[$id]))
			{
				continue;
			}
			$f = $fields[$id];
			$alias = $f['name'];
			if (isset($used[$alias]))
			{
				$alias = 'field_'.$alias;
			}
			$used[$alias] = TRUE;

			$col = 'field_id_'.$id;
			if (in_array($col, $legacy_cols, TRUE))
			{
				$expr = 'd.'.$q($col);
			}
			elseif ($f['storage'] === 'table')
			{
				$expr = '(SELECT f.'.$q($col).' FROM '.$q($prefix.'channel_data_field_'.$id).' f WHERE f.entry_id = t.entry_id ORDER BY f.id LIMIT 1)';
			}
			else
			{
				continue; // no storage at all
			}

			$select[] = $expr.' AS '.$q($alias);
			if ($f['type'] === 'date')
			{
				$select[] = 'FROM_UNIXTIME(NULLIF('.$expr.', 0)) AS '.$q($alias.'_at');
			}
		}

		return 'CREATE OR REPLACE SQL SECURITY INVOKER VIEW '.$q($view_name)." AS SELECT\n  "
			.implode(",\n  ", $select)
			."\nFROM ".$this->clt->t('channel_titles').' t'
			."\nLEFT JOIN ".$this->clt->t('channel_data').' d ON d.entry_id = t.entry_id'
			."\nWHERE t.channel_id IN (".implode(',', $channel_ids).')';
	}

	public function create($view_name, array $channel_names, $site_id = NULL)
	{
		$this->ensureRegistry();
		$sql = $this->sql($view_name, $channel_names, $site_id);
		$this->pdo->exec($sql);
		$st = $this->pdo->prepare('REPLACE INTO '.$this->clt->q($this->registryTable()).' (view_name, channel_names, site_id, updated_at) VALUES (?, ?, ?, NOW())');
		$st->execute(array($view_name, implode(',', $channel_names), $site_id));
		return $sql;
	}

	public function views()
	{
		$this->ensureRegistry();
		return $this->pdo->query('SELECT * FROM '.$this->clt->q($this->registryTable()).' ORDER BY view_name')->fetchAll(PDO::FETCH_ASSOC);
	}

	public function drop($view_name)
	{
		$this->ensureRegistry();
		if ( ! self::validName($view_name))
		{
			throw new InvalidArgumentException('Invalid view name.');
		}
		$this->pdo->exec('DROP VIEW IF EXISTS '.$this->clt->q($view_name));
		$st = $this->pdo->prepare('DELETE FROM '.$this->clt->q($this->registryTable()).' WHERE view_name = ?');
		$st->execute(array($view_name));
	}

	/**
	 * Rebuild every registered view. Returns [view_name => error|null].
	 */
	public function refresh()
	{
		$out = array();
		foreach ($this->views() as $v)
		{
			try
			{
				$this->create($v['view_name'], explode(',', $v['channel_names']), $v['site_id'] === NULL ? NULL : (int) $v['site_id']);
				$out[$v['view_name']] = NULL;
			}
			catch (Exception $e)
			{
				$out[$v['view_name']] = $e->getMessage();
			}
		}
		return $out;
	}
}
