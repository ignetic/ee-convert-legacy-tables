<?php  if ( ! defined('BASEPATH')) exit('No direct script access allowed');

/**
 * Convert tables ee4 Module Install/Update File
 *
 * @package		Convert_legacy_tables
 * @category	Module
 * @author		Simon Andersohn
 * @link		
 */
 
require_once PATH_THIRD.'convert_legacy_tables/config.php';


class Convert_legacy_tables_upd {
	
	public $version = CONVERT_LEGACY_TABLES_VERSION;
	public $class_name = CONVERT_LEGACY_TABLES_CLASS_NAME; 
	public $module_name; 

	
	/**
	 * Constructor
	 */
	public function __construct()
	{
		$this->module_name = ucfirst($this->class_name);
	}
	
	// ----------------------------------------------------------------
	
	/**
	 * Installation Method
	 *
	 * @return 	boolean 	TRUE
	 */
	public function install()
	{
		$mod_data = array(
			'module_name'			=> $this->module_name,
			'module_version'		=> $this->version,
			'has_cp_backend'		=> "y",
			'has_publish_fields'	=> 'n'
		);
		
		ee()->db->insert('modules', $mod_data);

		$this->ensure_tables();

		return TRUE;
	}

	// ----------------------------------------------------------------
	
	/**
	 * Uninstall
	 *
	 * @return 	boolean 	TRUE
	 */	
	public function uninstall()
	{
		$mod_id = ee()->db->select('module_id')
								->get_where('modules', array(
									'module_name'	=> $this->module_name
								))->row('module_id');
		
		if (ee()->db->table_exists('module_member_groups')) {
			ee()->db->where('module_id', $mod_id)
				->delete('module_member_groups');
		}	
		
		if (ee()->db->table_exists('module_member_roles')) {
			ee()->db->where('module_id', $mod_id)
				->delete('module_member_roles');
		}
		
		ee()->db->where('module_name', $this->module_name)
					 ->delete('modules');

		// Registries are dropped only when empty: the backups registry holds what
		// a restore needs, and the views registry lets views be rebuilt later.
		ee()->load->dbforge();
		foreach (array('convert_legacy_tables_backups', 'convert_legacy_tables_views') as $table)
		{
			if (ee()->db->table_exists($table) && ee()->db->count_all($table) == 0)
			{
				ee()->dbforge->drop_table($table);
			}
		}

		return TRUE;
	}
	
	// ----------------------------------------------------------------
	
	/**
	 * Module Updater
	 *
	 * @return 	boolean 	TRUE
	 */	
	public function update($current = '')
	{
		if (version_compare($current, '1.3.0', '<'))
		{
			$this->ensure_tables();
		}
		return TRUE;
	}

	private function ensure_tables()
	{
		Clt_ee::converter()->ensureRegistry();
		Clt_ee::views()->ensureRegistry();
	}
	
}
