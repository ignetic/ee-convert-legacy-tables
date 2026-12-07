<?php
include_once PATH_THIRD.'convert_legacy_tables/config.php';

// Global Clt_* classes live in libraries/
if ( ! defined('CONVERT_LEGACY_TABLES_AUTOLOAD'))
{
	define('CONVERT_LEGACY_TABLES_AUTOLOAD', TRUE);
	spl_autoload_register(function ($class) {
		if (strncmp($class, 'Clt_', 4) === 0)
		{
			$file = PATH_THIRD.'convert_legacy_tables/libraries/'.$class.'.php';
			if (is_file($file))
			{
				require_once $file;
			}
		}
	});
}

return array(
	'author'         => 'Simon Andersohn',
	'author_url'     => CONVERT_LEGACY_TABLES_DOCS_URL,
	'name'           => CONVERT_LEGACY_TABLES_NAME,
	'description'    => CONVERT_LEGACY_TABLES_DESCRIPTION,
	'version'        => CONVERT_LEGACY_TABLES_VERSION,
	'namespace'      => '\\',
	'settings_exist' => TRUE,
	'commands'       => array(
		'clt:convert' => 'Clt_command_convert',
		'clt:backups' => 'Clt_command_backups',
		'clt:view'    => 'Clt_command_view',
		'clt:tidy'    => 'Clt_command_tidy',
	),
);
