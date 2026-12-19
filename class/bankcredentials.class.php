<?php
/* Copyright (C) 2026 Data Rooster <arnaud@datarooster.io>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file        class/bankcredentials.class.php
 * \ingroup     bankimportapi
 * \brief       Storage of the bank API credentials (login and secret key) of each bank account
 */

/**
 * Bank API credentials, in a table only this module reads.
 *
 * They must not be extrafields of the bank account: the core decrypts the 'password' extrafields each time it loads
 * the account, then gives them to whoever can read it (REST API, HTML of the account card, substitution variables).
 * For the same reason, never copy them into a property or an array_options of a Dolibarr object.
 */
class BankApiCredentials
{
	/** Extrafields of the bank account that held the login and the secret key up to 3.4.17 */
	const OLD_LOGIN_FIELD = 'id_api';
	const OLD_KEY_FIELD = 'key_api';

	/** @var string */
	public $error = '';

	/** @var DoliDB */
	private $db;

	/** @var string */
	private $table;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->table = MAIN_DB_PREFIX.'bankimportapi_credentials';
	}

	/**
	 * The table is created when the module is enabled: it is missing between an upgrade of the files and the next activation
	 *
	 * @return bool
	 */
	public function tableExists()
	{
		return count($this->db->DDLListTables($this->db->database_name, $this->table)) > 0;
	}

	/**
	 * Credentials of a loaded bank account
	 *
	 * @param  Account $account Bank account, loaded with its extrafields
	 * @return string[]|false   array('login' => ..., 'key' => ...) with empty strings when not set, false on SQL error
	 */
	public function fetchForAccount($account)
	{
		// The old fields only exist until the module is enabled again after the upgrade: imports must work until then
		$oldLogin = isset($account->array_options['options_'.self::OLD_LOGIN_FIELD]) ? (string) $account->array_options['options_'.self::OLD_LOGIN_FIELD] : '';
		$oldKey = isset($account->array_options['options_'.self::OLD_KEY_FIELD]) ? (string) $account->array_options['options_'.self::OLD_KEY_FIELD] : '';
		if ($oldLogin !== '' || $oldKey !== '') {
			return array('login' => $oldLogin, 'key' => $oldKey);
		}

		return $this->fetch($account->id);
	}

	/**
	 * Credentials stored for a bank account
	 *
	 * @param  int $bankId      Bank account id
	 * @return string[]|false   array('login' => ..., 'key' => ...) with empty strings when not set, false on SQL error
	 */
	public function fetch($bankId)
	{
		$row = $this->fetchRow($bankId);
		if ($row === false) {
			return false;
		}

		$key = $this->decrypt($row['secret_key']);
		// dolDecrypt() returns the encrypted string when it can't decrypt it (the unique id of the instance has changed):
		// it must not be sent to the bank as if it were the key
		if (strpos($key, 'dolcrypt:') === 0) {
			$key = '';
		}

		return array('login' => $row['login'], 'key' => $key);
	}

	/**
	 * Save the credentials of a bank account
	 *
	 * @param  int    $bankId Bank account id
	 * @param  string $login  API login
	 * @param  string $key    API secret key, '' to keep the stored one
	 * @return int            1 if OK, <0 if KO
	 */
	public function save($bankId, $login, $key)
	{
		return $this->write($bankId, $login, $this->encrypt($key));
	}

	/**
	 * Delete the credentials of a bank account
	 *
	 * @param  int $bankId Bank account id
	 * @return int         1 if OK, <0 if KO
	 */
	public function delete($bankId)
	{
		return $this->execute("DELETE FROM ".$this->table." WHERE fk_bank = ".((int) $bankId));
	}

	/**
	 * Move the credentials of the old extrafields to the table, then delete these extrafields. Idempotent.
	 * The extrafields are only deleted once every copy has been read back, so a failure never loses a key.
	 *
	 * @return int 1 if OK, <0 if KO
	 */
	public function migrateExtrafields()
	{
		$extrafieldsTable = MAIN_DB_PREFIX.'bank_account_extrafields';
		$columns = array();
		foreach (array(self::OLD_LOGIN_FIELD, self::OLD_KEY_FIELD) as $column) {
			$resql = $this->db->DDLDescTable($extrafieldsTable, $column);
			if (!$resql) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			if ($this->db->num_rows($resql) > 0) {
				$columns[] = $column;
			}
		}

		if (!empty($columns)) {
			// The join leaves out the rows of deleted bank accounts, which the foreign key of the table would refuse
			$sql = "SELECT ef.fk_object, ef.".implode(", ef.", $columns);
			$sql .= " FROM ".$extrafieldsTable." as ef";
			$sql .= " INNER JOIN ".MAIN_DB_PREFIX."bank_account as b ON b.rowid = ef.fk_object";
			$resql = $this->db->query($sql);
			if (!$resql) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			while ($obj = $this->db->fetch_object($resql)) {
				$login = isset($obj->{self::OLD_LOGIN_FIELD}) ? (string) $obj->{self::OLD_LOGIN_FIELD} : '';
				$oldKey = isset($obj->{self::OLD_KEY_FIELD}) ? (string) $obj->{self::OLD_KEY_FIELD} : '';
				if ($login === '' && $oldKey === '') {
					continue;
				}
				// A key that is already encrypted is copied as is: even if it can't be decrypted now, it is not lost
				$key = $this->encrypt($oldKey);
				if ($this->write($obj->fk_object, $login, $key) < 0) {
					return -1;
				}
				$copy = $this->fetchRow($obj->fk_object);
				if ($copy === false || $copy['login'] !== $login
					|| ($oldKey !== '' && ($copy['secret_key'] !== $key || $this->decrypt($copy['secret_key']) !== $this->decrypt($oldKey)))) {
					$this->error = 'API credentials of bank account '.((int) $obj->fk_object).' not copied, the old fields are kept';
					return -1;
				}
			}
			$this->db->free($resql);
		}

		// ExtraFields::delete() only handles the current entity, but the files of the module and this table serve them all
		$sql = "DELETE FROM ".MAIN_DB_PREFIX."extrafields WHERE elementtype = 'bank_account'";
		$sql .= " AND name IN ('".self::OLD_LOGIN_FIELD."', '".self::OLD_KEY_FIELD."')";
		if ($this->execute($sql) < 0) {
			return -1;
		}
		foreach ($columns as $column) {
			if ($this->db->DDLDropField($extrafieldsTable, $column) < 0) {
				$this->error = $this->db->lasterror();
				return -1;
			}
		}

		return 1;
	}

	/**
	 * @param  int $bankId    Bank account id
	 * @return string[]|false array('login' => ..., 'secret_key' => ...) as stored, false on SQL error
	 */
	private function fetchRow($bankId)
	{
		$resql = $this->db->query("SELECT login, secret_key FROM ".$this->table." WHERE fk_bank = ".((int) $bankId));
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return false;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return array('login' => $obj ? (string) $obj->login : '', 'secret_key' => $obj ? (string) $obj->secret_key : '');
	}

	/**
	 * @param  int    $bankId    Bank account id
	 * @param  string $login     API login
	 * @param  string $storedKey Secret key as it must be stored, '' to keep the stored one
	 * @return int               1 if OK, <0 if KO
	 */
	private function write($bankId, $login, $storedKey)
	{
		$resql = $this->db->query("SELECT rowid FROM ".$this->table." WHERE fk_bank = ".((int) $bankId));
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		if ($this->db->num_rows($resql) > 0) {
			$sql = "UPDATE ".$this->table." SET login = '".$this->db->escape($login)."'";
			if ($storedKey !== '') {
				$sql .= ", secret_key = '".$this->db->escape($storedKey)."'";
			}
			$sql .= " WHERE fk_bank = ".((int) $bankId);
		} else {
			$sql = "INSERT INTO ".$this->table." (fk_bank, login, secret_key) VALUES (".((int) $bankId).", '".$this->db->escape($login)."', '".$this->db->escape($storedKey)."')";
		}

		return $this->execute($sql);
	}

	/**
	 * @param  string $sql Query without result
	 * @return int         1 if OK, <0 if KO
	 */
	private function execute($sql)
	{
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}

	/**
	 * @param  string $value Clear or already encrypted value
	 * @return string        Encrypted value (clear before Dolibarr 17, which has no reversible encryption)
	 */
	private function encrypt($value)
	{
		return ($value !== '' && function_exists('dolEncrypt')) ? dolEncrypt($value) : $value;
	}

	/**
	 * @param  string $value Stored value
	 * @return string        Clear value, or the stored one if it can't be decrypted
	 */
	private function decrypt($value)
	{
		return ($value !== '' && function_exists('dolDecrypt')) ? (string) dolDecrypt($value) : $value;
	}
}
