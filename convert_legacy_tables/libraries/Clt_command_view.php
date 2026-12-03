<?php

use ExpressionEngine\Cli\Cli;

/**
 * php system/ee/eecli.php clt:view --channel=orders --name=v_orders
 * php system/ee/eecli.php clt:view --list | --refresh | --drop=v_orders
 */
class Clt_command_view extends Cli
{
	public $name = 'Convert Legacy Tables: reporting views';
	public $signature = 'clt:view';
	public $description = 'Create a reporting VIEW with one row per entry and every field as a named column, whatever its storage.';
	public $summary = 'Create, list, refresh or drop reporting views';
	public $usage = 'php eecli.php clt:view --channel=orders[,more] [--name=v_orders] [--site=1] [--print] | --list | --refresh | --drop=v_orders';

	public $commandOptions = array(
		'channel,c:' => 'comma-separated channel names',
		'name,n:'    => 'view name (default v_<first channel>)',
		'site:'      => 'site id, when a channel name exists on more than one site',
		'print'      => 'print the SQL only, create nothing',
		'list'       => 'list registered views',
		'refresh'    => 'rebuild all registered views',
		'drop:'      => 'drop a registered view',
	);

	public function handle()
	{
		$views = Clt_ee::views();

		if ($this->option('--list', FALSE))
		{
			$rows = array();
			foreach ($views->views() as $v)
			{
				$rows[] = array($v['view_name'], $v['channel_names'], $v['site_id'], $v['updated_at']);
			}
			if ( ! $rows)
			{
				return 'No views.';
			}
			$this->table(array('View', 'Channels', 'Site', 'Updated'), $rows);
			return NULL;
		}

		if ($this->option('--refresh', FALSE))
		{
			foreach ($views->refresh() as $name => $err)
			{
				$err ? $this->error("{$name}: {$err}") : $this->write("{$name} rebuilt.");
			}
			return 'Done.';
		}

		if ($name = $this->option('--drop'))
		{
			$views->drop($name);
			return "Dropped view {$name}.";
		}

		if ( ! $this->option('--channel'))
		{
			$this->fail('--channel is required (or --list, --refresh, --drop).');
		}
		$channels = array_map('trim', explode(',', $this->option('--channel')));
		$name = $this->option('--name', 'v_'.$channels[0]);
		$site = $this->option('--site');
		$site = $site === NULL ? NULL : (int) $site;

		try
		{
			if ($this->option('--print', FALSE))
			{
				$this->write($views->sql($name, $channels, $site).';');
				return NULL;
			}
			$views->create($name, $channels, $site);
		}
		catch (Exception $e)
		{
			$this->fail($e->getMessage());
		}
		return "View {$name} created. It is rebuilt automatically after any field storage change made with this add-on; run clt:view --refresh after adding or removing fields.";
	}
}
