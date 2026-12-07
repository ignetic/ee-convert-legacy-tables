<?php

use ExpressionEngine\Cli\Cli;

/**
 * php system/ee/eecli.php clt:tidy                                    # report every field with stray rows
 * php system/ee/eecli.php clt:tidy --fields=product_sample --in-channel=advice,tips --empty-only
 * php system/ee/eecli.php clt:tidy --fields=product_sample --apply    # back up, then delete
 *
 * Report only unless --apply is given. Every tidy is backed up; restore with clt:backups --restore=ID.
 */
class Clt_command_tidy extends Cli
{
	public $name = 'Convert Legacy Tables: tidy stray rows';
	public $signature = 'clt:tidy';
	public $description = 'Report (and with --apply, delete after a backup) rows in per-field tables for entries whose channel does not use the field.';
	public $summary = 'Report or tidy stray rows in per-field tables';
	public $usage = 'php eecli.php clt:tidy [--fields=ID,name,...] [--group=ID|name,...] [--in-channel=name,...] [--orphans|--orphans-only] [--empty-only] [--apply] [--yes]';

	public $commandOptions = array(
		'fields,f:'   => 'comma-separated channel field ids or names (default: every field with stray rows)',
		'group,g:'    => 'comma-separated field group ids or names: their fields',
		'in-channel:' => 'only stray rows in these channels (comma-separated names; default: every channel that does not use the field)',
		'orphans'     => 'with --apply: also tidy rows of entries that no longer exist',
		'orphans-only' => 'with --apply: tidy only rows of entries that no longer exist',
		'empty-only'  => 'with --apply: leave rows with real content alone (tidy only NULL, empty or default values)',
		'apply'       => 'back up, then delete (without it nothing changes)',
		'yes,y'       => 'do not ask for confirmation',
	);

	public function handle()
	{
		$clt = Clt_ee::converter();
		$all = $clt->fields('channels');
		$by_name = array();
		foreach ($all as $f)
		{
			$by_name[$f['name']] = $f['id'];
		}

		$ids = NULL;
		if ($this->option('--fields') || $this->option('--group'))
		{
			$ids = array();
			foreach (array_filter(array_map('trim', explode(',', (string) $this->option('--fields'))), 'strlen') as $f)
			{
				if (ctype_digit($f) && isset($all[(int) $f])) $ids[] = (int) $f;
				elseif (isset($by_name[$f])) $ids[] = $by_name[$f];
				else $this->fail("Unknown field: {$f}");
			}
			if ($this->option('--group'))
			{
				try
				{
					$ids = array_merge($ids, $clt->groupFieldIds('channels', explode(',', $this->option('--group'))));
				}
				catch (Exception $e)
				{
					$this->fail($e->getMessage());
				}
			}
			$ids = array_values(array_unique($ids));
		}

		$channel_ids = NULL;
		if ($this->option('--in-channel'))
		{
			try
			{
				$channel_ids = $clt->channelIdsByName(explode(',', $this->option('--in-channel')));
			}
			catch (Exception $e)
			{
				$this->fail($e->getMessage());
			}
		}

		$report = $clt->strayReport($ids);
		if ( ! $report)
		{
			$this->complete('No stray rows found.');
		}

		$rows = array();
		foreach ($report as $r)
		{
			foreach ($r['pairs'] as $key => $p)
			{
				if ($channel_ids !== NULL && $key !== 'orphans' && ! in_array($p['channel_id'], $channel_ids, TRUE))
				{
					continue;
				}
				$rows[] = array(
					$r['id'].' '.$r['name'], $r['type'], $r['storage'],
					$key === 'orphans' ? '(orphans)' : $p['channel'],
					$p['rows'], $p['real'],
					substr(implode(' | ', $p['samples']), 0, 50),
					$r['eligible'] ? 'yes' : 'report only',
				);
			}
		}
		if ($rows)
		{
			$this->table(array('Field', 'Type', 'Storage', 'Channel', 'Rows', 'Real', 'Samples', 'Tidy'), $rows);
		}
		foreach ($report as $r)
		{
			foreach ($r['reasons'] as $m)
			{
				$this->write("{$r['id']} {$r['name']}: {$m}");
			}
		}
		$this->write("'Real' rows hold something other than NULL, '' or the column default.");

		if ( ! $this->option('--apply', FALSE))
		{
			$this->complete('Report only: nothing was changed. Name fields with --fields and add --apply to tidy them (always backed up).');
		}
		if ($ids === NULL)
		{
			$this->fail('--apply needs --fields or --group: tidy is opt-in per field.');
		}

		$orphans = (bool) $this->option('--orphans', FALSE);
		if ($this->option('--orphans-only', FALSE))
		{
			if ($channel_ids !== NULL)
			{
				$this->fail('--orphans-only cannot be combined with --in-channel.');
			}
			$orphans = TRUE;
			$channel_ids = array();
		}
		$empty_only = (bool) $this->option('--empty-only', FALSE);
		$items = array();
		$this->write('');
		foreach ($ids as $id)
		{
			$plan = $clt->tidyPlan($id, $channel_ids, $orphans, $empty_only);
			$f = $plan['field'];
			$this->write(($plan['ok'] ? '[ok]   ' : '[skip] ').$id.' '.($f ? "{$f['name']} ({$f['type']})" : ''));
			foreach ($plan['errors'] as $m)   $this->error('       '.$m);
			foreach ($plan['warnings'] as $m) $this->write('       warning: '.$m);
			foreach ($plan['info'] as $m)     $this->write('       '.$m);
			foreach ($plan['steps'] as $m)    $this->write('       - '.$m);
			if ($plan['ok'])
			{
				$items[$id] = array($channel_ids, $orphans, $empty_only);
			}
		}
		if ( ! $items)
		{
			$this->complete('Nothing to tidy.');
		}
		if ( ! $this->option('--yes', FALSE) && ! $this->confirm('Back up and delete stray rows of '.count($items).' fields now?'))
		{
			$this->complete('Cancelled.');
		}

		$failed = 0;
		foreach (Clt_ee::tidyMany($items) as $id => $r)
		{
			if ($r['ok'])
			{
				$this->info("Tidied {$id}: {$r['plan']['deleted']} rows, backup {$r['plan']['backup_table']}");
			}
			else
			{
				$failed++;
				$this->error("Failed {$id}: ".$r['message']);
			}
		}
		$this->write('Caches cleared. Restore with clt:backups --restore=ID. Drop backups once you are satisfied.');
		if ($failed)
		{
			$this->fail("{$failed} fields failed.");
		}
		return 'Done.';
	}
}
