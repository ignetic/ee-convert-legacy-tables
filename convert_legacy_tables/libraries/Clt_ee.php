<?php

/**
 * Convert Legacy Tables: EE glue
 *
 * Builds the converter on EE's own PDO connection (exceptions on, so failures are
 * reported per field instead of EE's SQL error page), clears caches whenever a
 * field's storage changes, and rebuilds registered reporting views afterwards.
 *
 * @package convert_legacy_tables
 */
class Clt_ee
{
	protected static $model_classes = array(
		'channels'   => 'ExpressionEngine\Model\Channel\ChannelField',
		'categories' => 'ExpressionEngine\Model\Category\CategoryField',
		'members'    => 'ExpressionEngine\Model\Member\MemberField',
	);

	protected static $converter;
	protected static $views;

	public static function pdo()
	{
		return ee('Database')->getConnection()->getNative();
	}

	/**
	 * @return Clt_converter
	 */
	public static function converter()
	{
		if ( ! self::$converter)
		{
			$db = ee()->db;
			self::$converter = new Clt_converter(self::pdo(), $db->dbprefix, $db->char_set, $db->dbcollat);
			self::$converter->setAfterChange(array('Clt_ee', 'clearCaches'));
		}
		return self::$converter;
	}

	/**
	 * @return Clt_views
	 */
	public static function views()
	{
		if ( ! self::$views)
		{
			self::$views = new Clt_views(self::converter(), self::pdo());
		}
		return self::$views;
	}

	protected static $data_tables = array(
		'channels'   => 'channel_data',
		'categories' => 'category_field_data',
		'members'    => 'member_data',
	);

	/**
	 * An error if config.php forces legacy_<data table> = 'n': EE would then ignore
	 * legacy columns, whatever the add-on writes to exp_config.
	 */
	public static function configOverrideError($type)
	{
		if ( ! isset(self::$data_tables[$type]))
		{
			return NULL;
		}
		$key = 'legacy_'.self::$data_tables[$type];
		$file = SYSPATH.'user/config/config.php';
		if (is_file($file) && preg_match('/\$config\[[\'"]'.$key.'[\'"]\]\s*=\s*[\'"]n[\'"]/', (string) file_get_contents($file)))
		{
			return "config.php sets \$config['{$key}'] = 'n', so EE ignores legacy columns. Remove that line before moving fields to legacy storage.";
		}
		return NULL;
	}

	/**
	 * Converter plan plus EE-level checks.
	 */
	public static function plan($type, $field_id, $direction, $backup = TRUE)
	{
		$plan = self::converter()->plan($type, $field_id, $direction, $backup);
		if ($direction === Clt_converter::TO_LEGACY && ($err = self::configOverrideError($type)))
		{
			$plan['errors'][] = $err;
			$plan['ok'] = FALSE;
		}
		return $plan;
	}

	/**
	 * Clear EE's caches and the field's cached column names after its storage flag changes.
	 */
	public static function clearCaches($type = NULL, $field_id = NULL)
	{
		ee()->load->driver('cache');
		ee()->load->library('functions');
		ee()->functions->clear_caching('all');

		if ($type && $field_id && isset(self::$model_classes[$type]))
		{
			ee()->cache->delete('/'.self::$model_classes[$type].'/'.(int) $field_id);
		}

		// this request's copy of the legacy_<table> flags (the converter keeps exp_config in step)
		foreach (self::$data_tables as $table)
		{
			$v = ee()->db->select('value')->where('site_id', 0)->where('key', 'legacy_'.$table)->get('config')->row('value');
			if ($v !== NULL && ee()->config->item('legacy_'.$table) !== $v)
			{
				ee()->config->set_item('legacy_'.$table, $v);
			}
		}

		// EE's DB layer caches table names and field names per table
		unset(ee()->db->data_cache['table_names']);
		foreach (array('channel_data', 'category_field_data', 'member_data') as $table)
		{
			unset(ee()->db->data_cache['field_names'][$table]);
		}
	}

	/**
	 * Convert several fields, one at a time. Fields that fail are reported and skipped;
	 * registered views are rebuilt once at the end.
	 *
	 * @return array results[field_id] = [ok, message, plan], views[name] = error|null
	 */
	public static function convertMany($type, array $field_ids, $direction, $backup)
	{
		@set_time_limit(0);
		// keep going if a proxy (e.g. Cloudflare's 100s limit) drops the connection,
		// so no field is left half-moved
		ignore_user_abort(TRUE);

		$clt = self::converter();
		$results = array();
		foreach ($field_ids as $id)
		{
			$id = (int) $id;
			if ($id <= 0)
			{
				continue;
			}
			try
			{
				if ($direction === Clt_converter::TO_LEGACY && ($err = self::configOverrideError($type)))
				{
					throw new RuntimeException($err);
				}
				$r = $clt->convert($type, $id, $direction, $backup);
				$results[$id] = array('ok' => TRUE, 'message' => '', 'plan' => $r);
			}
			catch (Exception $e)
			{
				$results[$id] = array('ok' => FALSE, 'message' => $e->getMessage(), 'plan' => NULL);
			}
		}

		$views = $type === 'channels' ? self::views()->refresh() : array();
		self::clearCaches();

		return array('results' => $results, 'views' => $views);
	}
}
