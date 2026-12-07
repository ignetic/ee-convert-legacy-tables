<?php

use ExpressionEngine\Cli\Cli;

/**
 * php system/ee/eecli.php clt:convert --to=legacy --channel=orders,purchased_items --dry-run
 * php system/ee/eecli.php clt:convert --to=table --fields=12,product_brand
 *
 * Runs from the command line, so no web proxy timeout cuts a conversion short.
 */
class Clt_command_convert extends Cli
{
	public $name = 'Convert Legacy Tables: convert';
	public $signature = 'clt:convert';
	public $description = 'Move fields between legacy storage and their own tables (dry run with --dry-run).';
	public $summary = 'Move fields between legacy storage and per-field tables';
	public $usage = 'php eecli.php clt:convert --to=legacy|table [--type=channels|categories|members] [--fields=ID,name,...] [--channel=name,...] [--group=ID|name,...] [--skip-stray] [--dry-run] [--no-backup] [--yes]';

	public $commandOptions = array(
		'to:'        => 'legacy (into the shared data table) or table (own table per field)',
		'type,t:'    => 'channels (default), categories or members',
		'fields,f:'  => 'comma-separated field ids or names',
		'channel,c:' => 'comma-separated channel names: every field of these channels that is not yet in the target storage',
		'group,g:'   => 'comma-separated field group ids or names (category group for --type=categories): every field of these groups not yet in the target storage',
		'site:'      => 'site id, when a channel name exists on more than one site',
		'skip-stray' => 'with --to=table (channel fields): copy only rows of entries whose channel uses the field; stray and orphan rows stay in the clt_ backup',
		'dry-run'    => 'show what would happen, change nothing',
		'no-backup'  => 'do not keep a clt_ backup of the old storage',
		'yes,y'      => 'do not ask for confirmation',
	);

	public function handle()
	{
		$to = $this->option('--to');
		$direction = $to === 'legacy' ? Clt_converter::TO_LEGACY : ($to === 'table' ? Clt_converter::TO_TABLE : NULL);
		if ( ! $direction)
		{
			$this->fail('--to=legacy or --to=table is required.');
		}
		$type = $this->option('--type', 'channels');
		if ( ! isset(Clt_converter::$types[$type]))
		{
			$this->fail('--type must be channels, categories or members.');
		}

		$skip_stray = (bool) $this->option('--skip-stray', FALSE);
		if ($skip_stray && ($direction !== Clt_converter::TO_TABLE || $type !== 'channels'))
		{
			$this->fail('--skip-stray only applies to --to=table with channel fields.');
		}
		if ($skip_stray && $this->option('--no-backup', FALSE))
		{
			$this->fail('--skip-stray needs a backup (the skipped rows are kept only there); drop --no-backup.');
		}

		$clt = Clt_ee::converter();
		$all = $clt->fields($type);
		$by_name = array();
		foreach ($all as $f)
		{
			$by_name[$f['name']] = $f['id'];
		}

		$ids = array();
		$source = $direction === Clt_converter::TO_LEGACY ? 'table' : 'legacy';

		if ($this->option('--channel'))
		{
			if ($type !== 'channels')
			{
				$this->fail('--channel only applies to --type=channels.');
			}
			$site = $this->option('--site');
			try
			{
				$channel_ids = $clt->channelFieldIds(array_map('trim', explode(',', $this->option('--channel'))), $site === NULL ? NULL : (int) $site);
			}
			catch (Exception $e)
			{
				$this->fail($e->getMessage());
			}
			foreach ($channel_ids as $id)
			{
				if (isset($all[$id]) && $all[$id]['storage'] === $source)
				{
					$ids[] = $id;
				}
			}
		}

		if ($this->option('--group'))
		{
			try
			{
				$group_ids = $clt->groupFieldIds($type, explode(',', $this->option('--group')));
			}
			catch (Exception $e)
			{
				$this->fail($e->getMessage());
			}
			foreach ($group_ids as $id)
			{
				if (isset($all[$id]) && $all[$id]['storage'] === $source)
				{
					$ids[] = $id;
				}
			}
		}

		if ($this->option('--fields'))
		{
			foreach (array_map('trim', explode(',', $this->option('--fields'))) as $f)
			{
				if (ctype_digit($f) && isset($all[(int) $f]))
				{
					$ids[] = (int) $f;
				}
				elseif (isset($by_name[$f]))
				{
					$ids[] = $by_name[$f];
				}
				else
				{
					$this->fail("Unknown field: {$f}");
				}
			}
		}

		$ids = array_values(array_unique($ids));
		if ( ! $ids)
		{
			$this->complete('No fields to convert (give --fields, --channel or --group; fields already in the target storage are skipped).');
		}

		$backup = ! $this->option('--no-backup', FALSE);
		$stats = $clt->dataTableStats($type);
		$this->write("Data table: ~{$stats['rows_estimate']} rows, {$stats['size_mb']} MB, {$stats['engine']} {$stats['row_format']}. Each ADD/DROP of legacy columns rebuilds it.");
		$this->write('Backup: '.($backup ? 'yes (clt_ tables)' : 'NO'));
		$this->write('Stray rows: '.($skip_stray ? 'skipped (kept in the backup)' : 'copied'));
		$this->write('');

		$ok_ids = array();
		$rebuilds = 0;
		foreach ($ids as $id)
		{
			$plan = Clt_ee::plan($type, $id, $direction, $backup, $skip_stray);
			$f = $plan['field'];
			$this->write(($plan['ok'] ? '[ok]   ' : '[skip] ').$id.' '.($f ? "{$f['name']} ({$f['type']})" : ''));
			foreach ($plan['errors'] as $m)   $this->error('       error: '.$m);
			foreach ($plan['warnings'] as $m) $this->write('       warning: '.$m);
			foreach ($plan['info'] as $m)     $this->write('       '.$m);
			foreach ($plan['steps'] as $m)    $this->write('       - '.$m);
			if ($plan['ok'])
			{
				$ok_ids[] = $id;
				$rebuilds += $plan['rebuilds'];
			}
		}
		$this->write('');
		$this->write(count($ok_ids).' of '.count($ids)." fields can be converted ({$rebuilds} table rebuilds).");

		if ($this->option('--dry-run', FALSE) || ! $ok_ids)
		{
			$this->complete('Dry run only: nothing was changed.');
		}

		if ( ! $this->option('--yes', FALSE) && ! $this->confirm('Convert '.count($ok_ids).' fields now?'))
		{
			$this->complete('Cancelled.');
		}

		$clt->setLogger(function ($sql) {
			$this->write('  > '.preg_replace('/\s+/', ' ', substr($sql, 0, 300)));
		});

		$out = Clt_ee::convertMany($type, $ok_ids, $direction, $backup, $skip_stray);
		$failed = 0;
		foreach ($out['results'] as $id => $r)
		{
			if ($r['ok'])
			{
				$this->info("Converted {$id}".($r['plan']['backup_table'] ? ", backup {$r['plan']['backup_table']}" : ''));
			}
			else
			{
				$failed++;
				$this->error("Failed {$id}: ".$r['message']);
			}
		}
		foreach ($out['views'] as $view => $err)
		{
			$err ? $this->error("View {$view} could not be rebuilt: {$err}") : $this->write("View {$view} rebuilt.");
		}
		$this->write('Caches cleared. Also clear any third-party caches (CE Cache, Speedy) if you use them.');

		if ($failed)
		{
			$this->fail("{$failed} fields failed.");
		}
		return 'Done.';
	}
}
