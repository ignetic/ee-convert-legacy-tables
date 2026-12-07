<?php

use ExpressionEngine\Cli\Cli;

/**
 * php system/ee/eecli.php clt:backups
 * php system/ee/eecli.php clt:backups --restore=3 [--force]
 * php system/ee/eecli.php clt:backups --drop=3
 */
class Clt_command_backups extends Cli
{
	public $name = 'Convert Legacy Tables: backups';
	public $signature = 'clt:backups';
	public $description = 'List, restore or drop the clt_ backups kept by clt:convert and clt:tidy.';
	public $summary = 'List, restore or drop field storage backups';
	public $usage = 'php eecli.php clt:backups [--restore=ID [--force]] [--drop=ID] [--drop-table=clt_name] [--yes]';

	public $commandOptions = array(
		'restore:'    => 'restore backup ID (shows what would change first)',
		'force'       => 'restore even if rows changed since the backup (those changes are discarded)',
		'drop:'       => 'drop backup ID',
		'drop-table:' => 'drop an unregistered clt_ table',
		'yes,y'       => 'do not ask for confirmation',
	);

	public function handle()
	{
		$clt = Clt_ee::converter();

		if ($id = $this->option('--restore'))
		{
			$plan = $clt->restorePlan((int) $id);
			foreach ($plan['errors'] as $m)   $this->error('error: '.$m);
			foreach ($plan['warnings'] as $m) $this->write('warning: '.$m);
			foreach ($plan['steps'] as $m)    $this->write('- '.$m);
			if ( ! $plan['ok'])
			{
				$this->fail('Cannot restore.');
			}
			if ($plan['changed'] && ! $this->option('--force', FALSE))
			{
				$this->fail('Rows changed since the backup; pass --force to discard those changes.');
			}
			if ( ! $this->option('--yes', FALSE) && ! $this->confirm('Restore backup '.(int) $id.'?'))
			{
				$this->complete('Cancelled.');
			}
			try
			{
				$r = $clt->restore((int) $id, TRUE);
				Clt_ee::views()->refresh();
				Clt_ee::clearCaches();
			}
			catch (Exception $e)
			{
				$this->fail($e->getMessage());
			}
			if ( ! empty($r['left_in_backup']))
			{
				$this->write("{$r['left_in_backup']} rows were skipped (their entry has a row again) and stay in the backup.");
			}
			return 'Restored. Caches cleared.';
		}

		if ($id = $this->option('--drop'))
		{
			$b = $clt->backup((int) $id);
			if ( ! $b)
			{
				$this->fail('Backup not found.');
			}
			if ( ! $this->option('--yes', FALSE) && ! $this->confirm("Drop {$b['backup_table']}?"))
			{
				$this->complete('Cancelled.');
			}
			$clt->dropBackup((int) $id);
			return "Dropped {$b['backup_table']}.";
		}

		if ($table = $this->option('--drop-table'))
		{
			if ( ! $this->option('--yes', FALSE) && ! $this->confirm("Drop {$table}?"))
			{
				$this->complete('Cancelled.');
			}
			try
			{
				$clt->dropUnregistered($table);
			}
			catch (Exception $e)
			{
				$this->fail($e->getMessage());
			}
			return "Dropped {$table}.";
		}

		$list = $clt->backups();
		if ( ! $list['backups'] && ! $list['unregistered'])
		{
			return 'No backups.';
		}
		$rows = array();
		foreach ($list['backups'] as $b)
		{
			$rows[] = array($b['backup_id'], $b['created_at'], $b['field_group'], $b['field_id'].' '.$b['field_name'], $b['direction'], $b['row_count'], $b['backup_table'].($b['exists'] ? '' : ' (missing)'));
		}
		if ($rows)
		{
			$this->table(array('ID', 'Created', 'Group', 'Field', 'Direction', 'Rows', 'Table'), $rows);
		}
		foreach ($list['unregistered'] as $t)
		{
			$this->write("Unregistered: {$t}");
		}
		$this->write('Backups are copied into DB dumps and staging copies too: drop them once you are satisfied.');
		return NULL;
	}
}
