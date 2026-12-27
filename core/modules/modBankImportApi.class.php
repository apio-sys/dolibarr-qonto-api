<?php
/* Copyright (C) 2004-2018  Laurent Destailleur     <eldy@users.sourceforge.net>
 * Copyright (C) 2018-2019  Nicolas ZABOURI         <info@inovea-conseil.com>
 * Copyright (C) 2019       Frédéric France         <frederic.france@netlogic.fr>
 * Copyright (C) 2020 SuperAdmin <florian.dufourg@gmail.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * 	\defgroup   bankimportapi     Module BankImportApi
 *  \brief      BankImportApi module descriptor.
 *
 *  \file       htdocs/bankimportapi/core/modules/modBankImportApi.class.php
 *  \ingroup    bankimportapi
 *  \brief      Description and activation file for module BankImportApi
 */

dol_include_once('/core/modules/DolibarrModules.class.php');

/**
 *  Description and activation class for module BankImportApi
 */
class modBankImportApi extends DolibarrModules
{
    /**
     * Constructor. Define names, constants, directories, boxes, permissions
     *
     * @param DoliDB $db Database handler
     */
    public function __construct($db)
    {
        global $langs, $conf;
        $this->db = $db;
        $this->numero = 141160; // TODO Go on page https://wiki.dolibarr.org/index.php/List_of_modules_id to reserve an id number for your module
        $this->rights_class = 'bankimportapi';
        $this->family = "financial";
        $this->module_position = '90';
        $this->name = preg_replace('/^mod/i', '', get_class($this));
        $this->description = "dolimportDesc";
        $this->descriptionlong = "dolimportDescLong";
        $this->editor_name = 'Florian DUFOURG';
        $this->editor_url = 'https://simple-soft.eu';
        $this->version = '3.4.23';
        $this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
        $this->picto = 'generic';
        $this->module_parts = array(
            'triggers' => 1,
            'login' => 0,
            'substitutions' => 0,
            'menus' => 0,
            'tpl' => 0,
            'barcode' => 0,
            'models' => 0,
            'theme' => 0,
            'css' => array(),
            'js' => array(),
            'moduleforexternal' => 0,
        );
        
		
        $this->dirs = array("/bankimportapi/temp");
        $this->config_page_url = array("setup.php@bankimportapi");
        $this->hidden = false;
        $this->depends = array();
        $this->requiredby = array(); // List of module class names as string to disable if this one is disabled. Example: array('modModuleToDisable1', ...)
        $this->conflictwith = array(); // List of module class names as string this module is in conflict with. Example: array('modModuleToDisable1', ...)
        $this->langfiles = array("bankimportapi@bankimportapi");
        $this->phpmin = array(5, 5); // Minimum version of PHP required by module
        $this->need_dolibarr_version = array(11, -3); // Minimum version of Dolibarr required by module
        $this->warnings_activation = array(); // Warning to show when we activate module. array('always'='text') or array('FR'='textfr','ES'='textes'...)
        $this->warnings_activation_ext = array(); // Warning to show when we activate an external module. array('always'='text') or array('FR'='textfr','ES'='textes'...)

        // Constants
        // List of particular constants to add when module is enabled (key, 'chaine', value, desc, visible, 'current' or 'allentities', deleteonunactive)
        // Example: $this->const=array(1 => array('BANKIMPORTAPI_MYNEWCONST1', 'chaine', 'myvalue', 'This is a constant to add', 1),
        //                             2 => array('BANKIMPORTAPI_MYNEWCONST2', 'chaine', 'myvalue', 'This is another constant to add', 0, 'current', 1)
        // );
        $this->const = array(
            // On by default; not deleted on deactivation so a user's choice survives re-activation
            1 => array('BANKIMPORTAPI_ALLOW_CREATE', 'chaine', '1', 'Allow "create and pay" actions', 0, 'current', 0),
            // Kept on deactivation, for all entities: without it, each activation would give 'write' back to the users who only have 'read'
            2 => array('BANKIMPORTAPI_WRITE_GRANTED', 'chaine', '1', 'Create/pay permission already granted to the users who had Read', 0, 'allentities', 0),
        );
		
        // Array to add new pages in new tabs
        $this->tabs = array();
		
		//$this->tabs[] = array('data'=>'bank_account:+import:Import:bankimportapi@bankimportapi:$conf->bankimportapi->enabled:/importfrombankcsv/mynewtab1.php?id=__ID__'); 

        // Some keys to add into the overwriting translation tables
        /*$this->overwrite_translation = array(
            'en_US:ParentCompany'=>'Parent company or reseller',
            'fr_FR:ParentCompany'=>'Maison mère ou revendeur'
        )*/

        if (!isset($conf->bankimportapi) || !isset($conf->bankimportapi->enabled)) {
            $conf->bankimportapi = new stdClass();
            $conf->bankimportapi->enabled = 0;
        }


        // Permissions provided by this module
        $this->rights = array();
        $r = 0;
        // Add here entries to declare new permissions
        /* BEGIN MODULEBUILDER PERMISSIONS */
        $this->rights[$r][0] = $this->numero + $r; // Permission id (must not be already used)
        $this->rights[$r][1] = 'Read objects of BankImportApi'; // Permission label
        $this->rights[$r][4] = 'mybankimports'; // In php code, permission will be checked by test if ($user->rights->bankimportapi->level1->level2)
        $this->rights[$r][5] = 'read'; // In php code, permission will be checked by test if ($user->rights->bankimportapi->level1->level2)
        $r++;

        // Dedicated write permission: required to create/pay/reconcile/link elements from the AJAX endpoints.
        $this->rights[$r][0] = $this->numero + $r; // Permission id (must not be already used)
        $this->rights[$r][1] = 'Create/pay elements from BankImportApi'; // Permission label
        $this->rights[$r][4] = 'mybankimports';
        $this->rights[$r][5] = 'write'; // Checked via $user->rights->bankimportapi->mybankimports->write
        $r++;
        /* END MODULEBUILDER PERMISSIONS */

        // Main menu entries to add

		//$this->buildMenu();

    }

    /**
     *  Function called when module is enabled.
     *  The init function add constants, boxes, permissions and menus (defined in constructor) into Dolibarr database.
     *  It also creates data directories
     *
     *  @param      string  $options    Options when enabling module ('', 'noboxes')
     *  @return     int             	1 if OK, 0 if KO
     */
    public function init($options = '')
    {
        global $conf, $langs;

        $result = $this->_load_tables('/bankimportapi/sql/');
        if ($result < 0) return -1; // Do not activate module if error 'not allowed' returned when loading module SQL queries (the _load_table run sql with run_sql with the error allowed parameter set to 'default')


        // Create extrafields during init
		dol_include_once('/core/class/extrafields.class.php');
		
        $extrafields = new ExtraFields($this->db);
		// The API login and secret key must never be extrafields (see BankApiCredentials)
		$result3=$extrafields->addExtraField(
			'bank_name_api',	//$attrname
			"BANK API",	//$label
			'select',	//$type (text,varchar,html,int,double,date,price,select,sellist,radio...)
			4,	//$pos
			10,	//$size
			'bank_account',	//$elementtype
			0,	//$unique = 0
			0,	//$required = 0
			'',	//$default_value = ''
			array('options'=>array('QONTO'=>'QONTO')),	//$param / list,
			0,	//$alwayseditable = 0
			'',	//$perms
			1,	//visibility
			0,	//$help = ''
			'',	//$computed = ''
			0,	//$entity = ''
			'bankimportapi@bankimportapi',		//$langfile = ''
			'$conf->bankimportapi->enabled',		//$enabled = '1'
			0		//totalizable
		);

        /*
        $result3=$extrafields->addExtraField(
			'qonto_account_nb',	//$attrname
			"QONTO_ACCOUNT_NUMBER",	//$label
			'select',	//$type (text,varchar,html,int,double,date,price,select,sellist,radio...)
			3,	//$pos
			10,	//$size
			'bank_account',	//$elementtype
			0,	//$unique = 0
			0,	//$required = 0
			'',	//$default_value = ''
			array('options'=>array('0'=>'0', '1'=>'1', '2'=>'2', '3'=>'3', '4'=>'4', '5'=>'5')),	//$param / list,
			0,	//$alwayseditable = 0
			'',	//$perms
			1,	//visibility
			'usually 0, if you do not know, let 0',	//$help = ''
			'',	//$computed = ''
			0,	//$entity = ''
			'bankimportapi@bankimportapi',		//$langfile = ''
			'$conf->bankimportapi->enabled',		//$enabled = '1'
			0		//totalizable
		);
        */


		dol_include_once('/bankimportapi/class/bankcredentials.class.php');
		$credentials = new BankApiCredentials($this->db);
		if ($credentials->migrateExtrafields() < 0) {
			$this->error = $credentials->error;
			return -1;
		}

        // Before _init(), which adds the constants read here
        $writeGranted = $this->isWriteAlreadyGranted();
        if ($writeGranted < 0) return -1;

        // Permissions
        $this->remove($options);
		
		$resultMenu = $this->buildMenu();
		
		if (empty($resultMenu)) return -1;

        $sql = array(
            // CSV import was removed in 3.0: drop its table and the constants it used on existing installs.
            "DROP TABLE IF EXISTS ".MAIN_DB_PREFIX."bankimportapi_csvlines",
            "DELETE FROM ".MAIN_DB_PREFIX."const WHERE name IN ('BANKIMPORTAPI_DATE_FORMAT', 'BANKIMPORTAPI_AMOUNT_FORMAT', 'BANKIMPORTAPI_PAYMENTMODE_FORMAT', 'BANKIMPORTAPI_PAYMENT_MODE_TRANSLATION_TAB')",
            // Settings without effect, removed from the setup page in 3.3.
            "DELETE FROM ".MAIN_DB_PREFIX."const WHERE name IN ('BANKIMPORTAPI_ONLY_OPENED_PROJECTS', 'BANKIMPORTAPI_LIST_PREFIXES')",
        );

        if (!$writeGranted) {
            // Upgrade from a version without the 'write' permission: grant it to every user/group that already holds 'read',
            // so existing installs keep working right after the upgrade (no manual re-grant needed).
            $sql[] = "INSERT INTO ".MAIN_DB_PREFIX."user_rights (entity, fk_user, fk_id) SELECT DISTINCT ur.entity, ur.fk_user, ".((int) $this->numero + 1)." FROM ".MAIN_DB_PREFIX."user_rights ur WHERE ur.fk_id = ".((int) $this->numero)." AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."user_rights e WHERE e.fk_user = ur.fk_user AND e.entity = ur.entity AND e.fk_id = ".((int) $this->numero + 1).")";
            $sql[] = "INSERT INTO ".MAIN_DB_PREFIX."usergroup_rights (entity, fk_usergroup, fk_id) SELECT DISTINCT gr.entity, gr.fk_usergroup, ".((int) $this->numero + 1)." FROM ".MAIN_DB_PREFIX."usergroup_rights gr WHERE gr.fk_id = ".((int) $this->numero)." AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."usergroup_rights e WHERE e.fk_usergroup = gr.fk_usergroup AND e.entity = gr.entity AND e.fk_id = ".((int) $this->numero + 1).")";
        }

        return $this->_init($sql, $options);
    }

    /**
     *  Tell if the users who had 'read' already received 'write', so that an activation never gives it back to a user
     *  who must only read.
     *
     *  Versions before 3.4.19 granted it without leaving a mark. They are recognized by BANKIMPORTAPI_ALLOW_CREATE,
     *  added after the 'write' permission, or by a user or group who holds 'write'.
     *
     *  @return     int                 1 if already granted, 0 if not, -1 if KO
     */
    private function isWriteAlreadyGranted()
    {
        $write = (int) $this->numero + 1;

        $sql = "SELECT (SELECT COUNT(*) FROM ".MAIN_DB_PREFIX."const WHERE ".$this->db->decrypt('name')." IN ('BANKIMPORTAPI_WRITE_GRANTED', 'BANKIMPORTAPI_ALLOW_CREATE'))";
        $sql .= " + (SELECT COUNT(*) FROM ".MAIN_DB_PREFIX."user_rights WHERE fk_id = ".$write.")";
        $sql .= " + (SELECT COUNT(*) FROM ".MAIN_DB_PREFIX."usergroup_rights WHERE fk_id = ".$write.") as nb";

        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        $obj = $this->db->fetch_object($resql);

        return $obj->nb > 0 ? 1 : 0;
    }

    /**
     *  Function called when module is disabled.
     *  Remove from database constants, boxes and permissions from Dolibarr database.
     *  Data directories are not deleted
     *
     *  @param      string	$options    Options when enabling module ('', 'noboxes')
     *  @return     int                 1 if OK, 0 if KO
     */
    public function remove($options = '')
    {
        $sql = array();
        return $this->_remove($sql, $options);
    }
	
	
    /**
     *  Function called to build the menu
	 *
     *  @return     int                 1 if OK, 0 if KO
     */
    public function buildMenu()
    {

		global $conf, $langs;
		
		$langs->loadLangs(array("bankimportapi@bankimportapi", "other"));

        $this->menu = array();
        $r = 0;

		require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
		dol_include_once('/bankimportapi/lib/bankimportapi.lib.php');

		$sql = "SELECT b.rowid, b.label, b.courant, b.rappro, ef.bank_name_api as options_bank_name_api";
		$sql .= " FROM ".MAIN_DB_PREFIX."bank_account as b";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account_extrafields as ef ON (b.rowid = ef.fk_object)";		
		$sql .= " WHERE b.entity = ".$conf->entity;
		$sql .= " AND b.clos = 0";
		$sql .= " AND ef.bank_name_api IS NOT NULL AND ef.bank_name_api <> ''";
		$sql .= " ORDER BY b.label";

		$resql = $this->db->query($sql);
		if ($resql)
		{
			$numr = $this->db->num_rows($resql);
			$i = 0;

			while ($i < $numr)
			{
				$objp = $this->db->fetch_object($resql);
				$i++;
				
				// Same test as bankApi::getBankDatas(), so the menu never lists an account the page refuses
				// (the select extrafield can hold '0' or '' when no bank API is chosen).
				if (empty($objp->options_bank_name_api)) continue;
				
				$refMainMenu = 'import'.$r;
				
				// The title is HTML, which the core prints as it is in the left menu: the account label must be escaped here
				$this->menu[$r++]=array(
					'fk_menu'=>'fk_mainmenu=bank',                          // '' if this is a top menu. For left menu, use 'fk_mainmenu=xxx' or 'fk_mainmenu=xxx,fk_leftmenu=yyy' where xxx is mainmenucode and yyy is a leftmenucode
					'type'=>'left',
					'titre'=>'<i class="fas fa-align-justify"></i> '.bankimportapiEscape($objp->label),
					'mainmenu'=>'bank',
					'leftmenu'=>$refMainMenu,
					'url'=>'/bankimportapi/bankimportapiindex.php?id_bank='.$objp->rowid,
					'langs'=>'',	        // Lang file to use (without .lang) by module. File must be in langs/code_CODE/ directory.
					'position'=>1+$r,
					'enabled'=>'$conf->bankimportapi->enabled',  // Define condition to show or hide menu entry. Use '$conf->dashboard->enabled' if entry must be visible if module is enabled.
					// Same rights as the page, which refuses the others
					'perms'=>'$user->rights->bankimportapi->mybankimports->read && $user->rights->banque->lire',
					'target'=>'',
					'user'=>0,				                // 0=Menu for internal users, 1=external users, 2=both
				);
			}
			return 1;
		}
		else {
			dol_print_error($this->db);
			return 0;
		}
    }
	
	
	
	
}