<?php  if ( ! defined('BASEPATH')) exit('No direct script access allowed');

/**
 * Convert Legacy Tables Control Panel
 *
 * Select fields -> dry run (preview) -> convert -> results. Every conversion is
 * verified before anything is dropped and can keep a clt_ backup.
 *
 * @package		Convert_legacy_tables
 * @category	Module
 * @author		Simon Andersohn
 */

require_once PATH_THIRD.'convert_legacy_tables/config.php';

class Convert_legacy_tables_mcp {

	public $class_name = CONVERT_LEGACY_TABLES_CLASS_NAME;
	public $version = CONVERT_LEGACY_TABLES_VERSION;

	private $field_extra = array();

	private static $titles = array(
		'channels'   => 'convert_channel_fields',
		'categories' => 'convert_category_fields',
		'members'    => 'convert_member_fields',
	);

	public function __construct()
	{
		$this->field_extra = array(
			'type' => 'html',
			'content' => '<div style="text-align:center; font-family:FontAwesome, \'Font Awesome 5 Free\', \'Font Awesome 6 Pro\'; font-weight:normal; font-size:40px; color:#ddd; pointer-events:none;">&#xf063; &#xf062;</div>'
		);
	}

	// ----------------------------------------------------------------
	// Field selection
	// ----------------------------------------------------------------

	public function index()
	{
		return $this->fields_form('channels');
	}

	public function categories()
	{
		return $this->fields_form('categories');
	}

	public function members()
	{
		return $this->fields_form('members');
	}

	private function fields_form($type)
	{
		ee('CP/Alert')->makeInline($this->class_name)
			->asWarning()
			->withTitle(lang('warning'))
			->addToBody(lang('warning_desc'))
			->now();

		$legacy_fields = array();
		$ee4_fields = array();
		$disabled = array();

		$clt = Clt_ee::converter();
		$picker = $this->tick_picker($type);

		foreach ($clt->fields($type) as $f)
		{
			// EE's checkbox field encodes labels itself
			$label = '['.$f['id'].'] '.$f['label'].': '.$f['name'].' - ['.$f['type'].']';
			if ($f['storage'] === 'legacy' || $f['storage'] === 'both')
			{
				$legacy_fields[$f['id']] = $label.($f['storage'] === 'both' ? ' (also has a table)' : '');
			}
			if ($f['storage'] === 'table' || $f['storage'] === 'both')
			{
				$ee4_fields[$f['id']] = $label.($f['fluid'] ? ' (Fluid)' : '');
				if ($f['fluid'])
				{
					$disabled[] = $f['id'];
				}
			}
		}

		// ticked by channel / group (server side: EE renders long checkbox lists with React)
		$ticked = array_diff($picker['ids'], $disabled);
		$legacy_ticked = array_values(array_intersect($ticked, array_keys($legacy_fields)));
		$ee4_ticked = array_values(array_intersect($ticked, array_keys($ee4_fields)));

		$vars['alerts_name'] = $this->class_name;
		$vars['sections'] = array();
		if ($picker['html'] !== '')
		{
			$vars['sections'][0][] = array(
				'title' => 'tick_fields_of',
				'desc' => 'tick_fields_of_desc',
				'fields' => array('tick_picker' => array('type' => 'html', 'content' => $picker['html'])),
			);
		}
		$vars['sections'][0][] = array(
					'title' => 'legacy_fields',
					'desc' => 'legacy_fields_desc',
					'fields' => array(
						'legacy_fields' => array('type' => 'checkbox', 'choices' => $legacy_fields, 'value' => $legacy_ticked),
						'legacy_fields_text' => $this->field_extra,
					),
		);
		if ($type === 'channels')
		{
			$vars['sections'][0][] = array(
				'title' => 'skip_stray',
				'desc' => 'skip_stray_desc',
				'fields' => array('skip_stray' => array('type' => 'checkbox', 'choices' => array('y' => lang('skip_stray_label')))),
			);
		}
		$vars['sections'][0][] = array(
					'title' => 'ee4_fields',
					'desc' => 'ee4_fields_desc',
					'desc_cont' => 'ee4_fields_desc_warn',
					'fields' => array(
						'ee4_fields' => array('type' => 'checkbox', 'choices' => $ee4_fields, 'disabled_choices' => $disabled, 'value' => $ee4_ticked),
					),
		);

		$vars += array(
			'base_url' => ee('CP/URL', 'addons/settings/convert_legacy_tables/preview/'.$type),
			'cp_page_title' => lang(self::$titles[$type]),
			'save_btn_text' => 'btn_preview',
			'save_btn_text_working' => 'btn_checking',
		);

		$this->create_sidebar();

		return ee('View')->make('ee:_shared/form')->render($vars);
	}

	// ----------------------------------------------------------------
	// Dry run, convert, results
	// ----------------------------------------------------------------

	public function preview($type = 'channels')
	{
		$type = $this->valid_type($type);
		$to_table = $this->posted_ids('legacy_fields');
		$to_legacy = $this->posted_ids('ee4_fields');

		if ( ! $to_table && ! $to_legacy)
		{
			ee('CP/Alert')->makeBanner('convert-tables-ee4')->asIssue()->withTitle(lang('no_fields_selected'))->defer();
			ee()->functions->redirect($this->type_url($type));
		}

		$skip_stray = $type === 'channels' && $this->posted_skip_stray();
		$clt = Clt_ee::converter();
		$plans = array();
		foreach ($to_table as $id)
		{
			$plans[] = Clt_ee::plan($type, $id, Clt_converter::TO_TABLE, TRUE, $skip_stray);
		}
		foreach ($to_legacy as $id)
		{
			$plans[] = Clt_ee::plan($type, $id, Clt_converter::TO_LEGACY);
		}

		$rebuilds = 0;
		$ok = 0;
		foreach ($plans as $p)
		{
			if ($p['ok'])
			{
				$ok++;
				$rebuilds += $p['rebuilds'];
			}
		}

		$stats = $clt->dataTableStats($type);
		$cli = array();
		if ($to_table) $cli[] = 'php system/ee/eecli.php clt:convert --type='.$type.' --to=table --fields='.implode(',', $to_table).($skip_stray ? ' --skip-stray' : '');
		if ($to_legacy) $cli[] = 'php system/ee/eecli.php clt:convert --type='.$type.' --to=legacy --fields='.implode(',', $to_legacy);

		$this->create_sidebar();

		return array(
			'heading' => lang('preview_title'),
			'breadcrumb' => array((string) $this->type_url($type) => lang(self::$titles[$type])),
			'body' => ee('View')->make('convert_legacy_tables:preview')->render(array(
				'type' => $type,
				'plans' => $plans,
				'ok_count' => $ok,
				'rebuilds' => $rebuilds,
				'stats' => $stats,
				'cli' => $cli,
				'skip_stray' => $skip_stray && $to_table,
				'action' => ee('CP/URL', 'addons/settings/convert_legacy_tables/run/'.$type),
				'back' => $this->type_url($type),
			)),
		);
	}

	public function run($type = 'channels')
	{
		$type = $this->valid_type($type);
		if (ee()->input->server('REQUEST_METHOD') !== 'POST')
		{
			ee()->functions->redirect($this->type_url($type));
		}

		$skip_stray = $type === 'channels' && $this->posted_skip_stray();
		// skipped stray rows are kept only in the backup
		$backup = $skip_stray || ee()->input->post('backup') === 'y';
		$to_table = Clt_ee::convertMany($type, $this->posted_ids('to_table'), Clt_converter::TO_TABLE, $backup, $skip_stray);
		$to_legacy = Clt_ee::convertMany($type, $this->posted_ids('to_legacy'), Clt_converter::TO_LEGACY, $backup);

		$this->create_sidebar();

		return array(
			'heading' => lang('results_title'),
			'breadcrumb' => array((string) $this->type_url($type) => lang(self::$titles[$type])),
			'body' => ee('View')->make('convert_legacy_tables:results')->render(array(
				'type' => $type,
				'results' => $to_table['results'] + $to_legacy['results'],
				'views' => array_merge($to_table['views'], $to_legacy['views']),
				'backup' => $backup,
				'back' => $this->type_url($type),
				'backups_url' => ee('CP/URL', 'addons/settings/convert_legacy_tables/backups'),
				'cache_url' => ee('CP/URL')->make('utilities/cache'),
			)),
		);
	}

	// ----------------------------------------------------------------
	// Backups
	// ----------------------------------------------------------------

	public function backups()
	{
		$list = Clt_ee::converter()->backups();
		$this->create_sidebar();

		return array(
			'heading' => lang('backups_title'),
			'body' => ee('View')->make('convert_legacy_tables:backups')->render(array(
				'backups' => $list['backups'],
				'unregistered' => $list['unregistered'],
				'restore_url' => ee('CP/URL', 'addons/settings/convert_legacy_tables/restore'),
				'drop_url' => ee('CP/URL', 'addons/settings/convert_legacy_tables/drop_backup'),
			)),
		);
	}

	public function restore($backup_id = 0)
	{
		$clt = Clt_ee::converter();

		if (ee()->input->server('REQUEST_METHOD') === 'POST')
		{
			try
			{
				$r = $clt->restore((int) $backup_id, ee()->input->post('force') === 'y');
				Clt_ee::views()->refresh();
				Clt_ee::clearCaches();
				ee('CP/Alert')->makeBanner('convert-tables-ee4')->asSuccess()->withTitle(lang('restore_success'))
					->addToBody(lang('caches_cleared').( ! empty($r['left_in_backup']) ? ' '.sprintf(lang('restore_left_in_backup'), (int) $r['left_in_backup']) : ''))->defer();
			}
			catch (Exception $e)
			{
				ee('CP/Alert')->makeBanner('convert-tables-ee4')->asIssue()->withTitle(lang('restore_failed'))->addToBody(htmlspecialchars($e->getMessage()))->defer();
			}
			ee()->functions->redirect(ee('CP/URL', 'addons/settings/convert_legacy_tables/backups'));
		}

		$this->create_sidebar();

		return array(
			'heading' => lang('restore_title'),
			'breadcrumb' => array((string) ee('CP/URL', 'addons/settings/convert_legacy_tables/backups') => lang('backups_title')),
			'body' => ee('View')->make('convert_legacy_tables:restore')->render(array(
				'plan' => $clt->restorePlan((int) $backup_id),
				'action' => ee('CP/URL', 'addons/settings/convert_legacy_tables/restore/'.(int) $backup_id),
				'back' => ee('CP/URL', 'addons/settings/convert_legacy_tables/backups'),
			)),
		);
	}

	public function drop_backup()
	{
		if (ee()->input->server('REQUEST_METHOD') === 'POST')
		{
			$clt = Clt_ee::converter();
			try
			{
				if ($id = (int) ee()->input->post('backup_id'))
				{
					$clt->dropBackup($id);
				}
				elseif ($table = ee()->input->post('table'))
				{
					$clt->dropUnregistered($table);
				}
				ee('CP/Alert')->makeBanner('convert-tables-ee4')->asSuccess()->withTitle(lang('backup_dropped'))->defer();
			}
			catch (Exception $e)
			{
				ee('CP/Alert')->makeBanner('convert-tables-ee4')->asIssue()->withTitle(htmlspecialchars($e->getMessage()))->defer();
			}
		}
		ee()->functions->redirect(ee('CP/URL', 'addons/settings/convert_legacy_tables/backups'));
	}

	// ----------------------------------------------------------------
	// Stray data (rows for entries whose channel does not use the field)
	// ----------------------------------------------------------------

	public function stray()
	{
		// filters: tick_group = fields of these groups; tick_channel = stray rows in these channels
		$picker = $this->tick_picker('channels', 'addons/settings/convert_legacy_tables/stray', TRUE);
		$clt = Clt_ee::converter();
		$split = function ($v) { return array_values(array_filter(array_map('trim', explode(',', (string) $v)), 'strlen')); };
		$fields = NULL;
		$in_channels = NULL;
		try
		{
			if ($groups = $split(ee()->input->get('tick_group')))
			{
				$fields = $clt->groupFieldIds('channels', $groups);
			}
			if ($names = $split(ee()->input->get('tick_channel')))
			{
				$in_channels = $clt->channelIdsByName($names);
			}
		}
		catch (Exception $e)
		{
			// unknown name in the URL: show everything
		}
		$report = Clt_ee::strayReport($fields);
		if ($in_channels !== NULL)
		{
			foreach ($report as $id => &$r)
			{
				$r['pairs'] = array_filter($r['pairs'], function ($p) use ($in_channels) { return in_array($p['channel_id'], $in_channels, TRUE); });
				if ( ! $r['pairs']) unset($report[$id]);
			}
			unset($r);
		}
		$this->create_sidebar();

		return array(
			'heading' => lang('stray_title'),
			'body' => ee('View')->make('convert_legacy_tables:stray')->render(array(
				'report' => $report,
				'picker' => $picker['html'],
				'action' => ee('CP/URL', 'addons/settings/convert_legacy_tables/stray_preview'),
			)),
		);
	}

	/**
	 * pairs[] = "field_id:channel_id" or "field_id:orphans" -> field_id => [channel_ids, orphans, empty_only]
	 */
	private function posted_pairs()
	{
		$empty_only = ee()->input->post('empty_only') === 'y';
		$items = array();
		foreach ((array) ee()->input->post('pairs') as $pair)
		{
			if ( ! preg_match('/^(\d+):(\d+|orphans)$/', (string) $pair, $m))
			{
				continue;
			}
			$id = (int) $m[1];
			if ( ! isset($items[$id]))
			{
				$items[$id] = array(array(), FALSE, $empty_only);
			}
			if ($m[2] === 'orphans')
			{
				$items[$id][1] = TRUE;
			}
			else
			{
				$items[$id][0][] = (int) $m[2];
			}
		}
		return $items;
	}

	public function stray_preview()
	{
		$items = $this->posted_pairs();
		if ( ! $items)
		{
			ee('CP/Alert')->makeBanner('convert-tables-ee4')->asIssue()->withTitle(lang('no_pairs_selected'))->defer();
			ee()->functions->redirect(ee('CP/URL', 'addons/settings/convert_legacy_tables/stray'));
		}
		$clt = Clt_ee::converter();
		$plans = array();
		$rows = 0;
		$cli = array();
		$names = $clt->channelNames();
		foreach ($items as $id => $o)
		{
			$p = $clt->tidyPlan($id, $o[0], $o[1], $o[2]);
			$plans[] = $p;
			if ($p['ok'])
			{
				$rows += $p['rows'];
				$chs = array_map(function ($c) use ($names) { return isset($names[$c]) ? $names[$c] : $c; }, $o[0]);
				$cli[] = 'php system/ee/eecli.php clt:tidy --fields='.$id.($chs ? ' --in-channel='.implode(',', $chs).($o[1] ? ' --orphans' : '') : ($o[1] ? ' --orphans-only' : '')).($o[2] ? ' --empty-only' : '').' --apply';
			}
		}
		$this->create_sidebar();

		return array(
			'heading' => lang('stray_preview_title'),
			'breadcrumb' => array((string) ee('CP/URL', 'addons/settings/convert_legacy_tables/stray') => lang('stray_title')),
			'body' => ee('View')->make('convert_legacy_tables:stray_preview')->render(array(
				'plans' => $plans,
				'rows' => $rows,
				'cli' => $cli,
				'pairs' => (array) ee()->input->post('pairs'),
				'empty_only' => ee()->input->post('empty_only') === 'y',
				'action' => ee('CP/URL', 'addons/settings/convert_legacy_tables/stray_run'),
				'back' => ee('CP/URL', 'addons/settings/convert_legacy_tables/stray'),
			)),
		);
	}

	public function stray_run()
	{
		if (ee()->input->server('REQUEST_METHOD') !== 'POST')
		{
			ee()->functions->redirect(ee('CP/URL', 'addons/settings/convert_legacy_tables/stray'));
		}
		$results = Clt_ee::tidyMany($this->posted_pairs());
		$this->create_sidebar();

		return array(
			'heading' => lang('stray_results_title'),
			'breadcrumb' => array((string) ee('CP/URL', 'addons/settings/convert_legacy_tables/stray') => lang('stray_title')),
			'body' => ee('View')->make('convert_legacy_tables:stray_results')->render(array(
				'results' => $results,
				'back' => ee('CP/URL', 'addons/settings/convert_legacy_tables/stray'),
				'backups_url' => ee('CP/URL', 'addons/settings/convert_legacy_tables/backups'),
				'cache_url' => ee('CP/URL')->make('utilities/cache'),
			)),
		);
	}

	// ----------------------------------------------------------------
	// Reporting views
	// ----------------------------------------------------------------

	public function views()
	{
		$views = Clt_ee::views();

		if (ee()->input->server('REQUEST_METHOD') === 'POST')
		{
			try
			{
				$action = ee()->input->post('action');
				if ($action === 'create')
				{
					$channels = array_filter((array) ee()->input->post('channels'));
					$name = trim((string) ee()->input->post('view_name'));
					if ( ! $channels)
					{
						throw new InvalidArgumentException(lang('view_no_channels'));
					}
					$views->create($name !== '' ? $name : 'v_'.reset($channels), array_values($channels));
				}
				elseif ($action === 'refresh')
				{
					foreach ($views->refresh() as $view => $err)
					{
						if ($err) throw new RuntimeException("{$view}: {$err}");
					}
				}
				elseif ($action === 'drop')
				{
					$views->drop((string) ee()->input->post('view_name'));
				}
				ee('CP/Alert')->makeBanner('convert-tables-ee4')->asSuccess()->withTitle(lang('views_saved'))->defer();
			}
			catch (Exception $e)
			{
				ee('CP/Alert')->makeBanner('convert-tables-ee4')->asIssue()->withTitle(htmlspecialchars($e->getMessage()))->defer();
			}
			ee()->functions->redirect(ee('CP/URL', 'addons/settings/convert_legacy_tables/views'));
		}

		$channels = ee()->db->select('channel_name, channel_title')->order_by('channel_title')->get('channels')->result_array();
		$this->create_sidebar();

		return array(
			'heading' => lang('views_title'),
			'body' => ee('View')->make('convert_legacy_tables:views')->render(array(
				'views' => $views->views(),
				'channels' => $channels,
				'action' => ee('CP/URL', 'addons/settings/convert_legacy_tables/views'),
			)),
		);
	}

	// ----------------------------------------------------------------
	// Table engine tool
	// ----------------------------------------------------------------

	private function prefixed_tables()
	{
		$out = array();
		$st = Clt_ee::pdo()->prepare(
			'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\' AND TABLE_NAME LIKE ? ORDER BY TABLE_NAME'
		);
		$st->execute(array(str_replace('_', '\\_', ee()->db->dbprefix).'%'));
		foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row)
		{
			$out[$row['TABLE_NAME']] = $row['ENGINE'];
		}
		return $out;
	}

	public function tables_engine()
	{
		$innodb_tables = array();
		$myisam_tables = array();

		foreach ($this->prefixed_tables() as $table => $engine)
		{
			if ($engine === 'InnoDB')
			{
				$innodb_tables[$table] = $table;
			}
			else
			{
				$myisam_tables[$table] = $table.' ('.$engine.')';
			}
		}

		$vars['alerts_name'] = $this->class_name;
		$vars['sections'] = array(
			array(
				array(
					'title' => 'myisam_tables',
					'desc' => 'myisam_tables_desc',
					'fields' => array(
						'myisam_tables' => array(
							'type' => 'checkbox',
							'choices' => $myisam_tables,
							'disabled_choices' => array(ee()->db->dbprefix.'low_search_indexes'),
						),
						'legacy_fields_text' => $this->field_extra,
					),
				),
				array(
					'title' => 'innodb_tables',
					'desc' => 'innodb_tables_desc',
					'fields' => array(
						'innodb_tables' => array('type' => 'checkbox', 'choices' => $innodb_tables),
					),
				),
			),
		);

		$vars += array(
			'base_url' => ee('CP/URL', 'addons/settings/convert_legacy_tables/convert_tables_engine'),
			'cp_page_title' => lang('convert_tables_engine'),
			'save_btn_text' => 'convert_tables_engine',
			'save_btn_text_working' => 'btn_converting',
		);

		$this->create_sidebar();

		return ee('View')->make('ee:_shared/form')->render($vars);
	}

	public function convert_tables_engine()
	{
		@set_time_limit(0);
		ignore_user_abort(TRUE);

		$tables = $this->prefixed_tables();
		$pdo = Clt_ee::pdo();
		$success_count = 0;
		$fail_count = 0;
		$errors = array();

		$jobs = array(
			'InnoDB' => (array) ee()->input->post('myisam_tables'),
			'MyISAM' => (array) ee()->input->post('innodb_tables'),
		);

		foreach ($jobs as $engine => $names)
		{
			foreach ($names as $table)
			{
				// only tables with this site's prefix that exist, and not the excluded one
				if ( ! isset($tables[$table]) || $table === ee()->db->dbprefix.'low_search_indexes')
				{
					continue;
				}
				try
				{
					$pdo->exec('ALTER TABLE `'.str_replace('`', '``', $table).'` ENGINE='.$engine);
					$success_count++;
				}
				catch (Exception $e)
				{
					$fail_count++;
					$errors[] = htmlspecialchars($table.': '.$e->getMessage());
				}
			}
		}

		$alert = ee('CP/Alert')->makeBanner('convert-tables-ee4');
		if ($fail_count === 0)
		{
			$alert->asSuccess()->withTitle(lang('convert_engine_success'));
		}
		else
		{
			$alert->asWarning()->withTitle(lang('convert_engine_warning'));
		}
		$alert->addToBody(lang('convert_engine_success_desc')." - Success: {$success_count}, Fail: {$fail_count}");
		if ($errors)
		{
			$alert->addToBody($errors);
		}
		$alert->defer();

		ee()->functions->redirect(ee('CP/URL', 'addons/settings/convert_legacy_tables/tables_engine'));
	}

	// ----------------------------------------------------------------

	/**
	 * "Tick fields of channel / field group" dropdowns. Picks come from the query string
	 * (tick_channel=a,b & tick_group=1,2) and add up; returns the ticked field ids and the html.
	 */
	private function tick_picker($type, $page = NULL, $show = FALSE)
	{
		$clt = Clt_ee::converter();
		$split = function ($v) { return array_values(array_filter(array_map('trim', explode(',', (string) $v)), 'strlen')); };
		$sel_channels = $type === 'channels' ? $split(ee()->input->get('tick_channel')) : array();
		$sel_groups = $type !== 'members' ? array_map('intval', $split(ee()->input->get('tick_group'))) : array();

		$channels = $type === 'channels' ? $clt->channels() : array();
		$groups = $clt->groups($type);
		$sel_channels = array_values(array_intersect($sel_channels, array_keys($channels)));
		$sel_groups = array_values(array_intersect($sel_groups, array_keys($groups)));

		$ids = array();
		try
		{
			if ($sel_channels) $ids = array_merge($ids, $clt->channelFieldIds($sel_channels));
			if ($sel_groups) $ids = array_merge($ids, $clt->groupFieldIds($type, $sel_groups));
		}
		catch (Exception $e)
		{
			// a channel name on several sites: fall back to no ticks
		}
		$ids = array_values(array_unique($ids));

		if ( ! $channels && ! $groups)
		{
			return array('ids' => $ids, 'html' => '');
		}

		$page = $page ?: 'addons/settings/convert_legacy_tables'.($type === 'channels' ? '' : '/'.$type);
		$url = function ($chs, $grs) use ($page) {
			$qs = array();
			if ($chs) $qs['tick_channel'] = implode(',', $chs);
			if ($grs) $qs['tick_group'] = implode(',', $grs);
			return ee('CP/URL')->make($page, $qs)->compile();
		};
		$h = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
		$select = function ($label, $options, $selected, $make) use ($h) {
			$out = '<select onchange="if(this.value){window.location=this.value}" style="max-width:320px; margin:0 1em .5em 0">';
			$out .= '<option value="">'.$h($label).'</option>';
			foreach ($options as $key => $name)
			{
				if (in_array($key, $selected, TRUE)) continue;
				$out .= '<option value="'.$h($make($key)).'">'.$h($name).'</option>';
			}
			return $out.'</select>';
		};

		$html = '';
		if ($channels)
		{
			$html .= $select(lang($show ? 'show_channel' : 'tick_channel'), $channels, $sel_channels, function ($c) use ($url, $sel_channels, $sel_groups) {
				return $url(array_merge($sel_channels, array($c)), $sel_groups);
			});
		}
		if ($groups)
		{
			$html .= $select(lang($show ? 'show_field_group' : ($type === 'categories' ? 'tick_category_group' : 'tick_field_group')), $groups, $sel_groups, function ($g) use ($url, $sel_channels, $sel_groups) {
				return $url($sel_channels, array_merge($sel_groups, array((int) $g)));
			});
		}

		if ($sel_channels || $sel_groups)
		{
			$picked = array();
			foreach ($sel_channels as $c) $picked[] = $h($channels[$c]);
			foreach ($sel_groups as $g) $picked[] = $h($groups[$g]);
			$html .= '<p>'.sprintf(lang($show ? 'showing_from' : 'ticked_from'), count($ids), implode(', ', $picked))
				.' <a href="'.$h($url(array(), array())).'">'.lang('clear_ticks').'</a></p>';
		}

		return array('ids' => $ids, 'html' => $html);
	}

	private function valid_type($type)
	{
		return isset(self::$titles[$type]) ? $type : 'channels';
	}

	private function type_url($type)
	{
		return ee('CP/URL', 'addons/settings/convert_legacy_tables'.($type === 'channels' ? '' : '/'.$type));
	}

	private function posted_ids($key)
	{
		$ids = array();
		foreach ((array) ee()->input->post($key) as $id)
		{
			if ((int) $id > 0)
			{
				$ids[] = (int) $id;
			}
		}
		return array_values(array_unique($ids));
	}

	/**
	 * The CP checkbox posts skip_stray[] = y; the preview form posts skip_stray = y.
	 */
	private function posted_skip_stray()
	{
		return in_array('y', (array) ee()->input->post('skip_stray'), TRUE);
	}

	private function create_sidebar()
	{
		$sidebar = ee('CP/Sidebar')->make();

		$module_sidebar = $sidebar->addHeader(lang('convert_tables_title'));
		$module_list = $module_sidebar->addBasicList();
		$module_list->addItem(lang('convert_channel_fields'), ee('CP/URL', 'addons/settings/convert_legacy_tables'));
		$module_list->addItem(lang('convert_category_fields'), ee('CP/URL', 'addons/settings/convert_legacy_tables/categories'));
		$module_list->addItem(lang('convert_member_fields'), ee('CP/URL', 'addons/settings/convert_legacy_tables/members'));
		$module_list->addItem(lang('backups_title'), ee('CP/URL', 'addons/settings/convert_legacy_tables/backups'));
		$module_list->addItem(lang('stray_title'), ee('CP/URL', 'addons/settings/convert_legacy_tables/stray'));
		$module_list->addItem(lang('views_title'), ee('CP/URL', 'addons/settings/convert_legacy_tables/views'));
		$module_list->addItem(lang('convert_tables_engine'), ee('CP/URL', 'addons/settings/convert_legacy_tables/tables_engine'));
	}
}
// End of file
