<?php

use Episciences\User\Validate\SupportedCharacters;

/**
 * Mapper pour le modèle de la table utilisateurs CCSD
 * @author rtournoy
 *
 */
class Ccsd_User_Models_UserMapper {

    /** @var array<int, array<string, mixed>> Request-level cache keyed by UID */
    private static array $_cache = [];

    /** @var Zend_Db_Table_Abstract */
    protected $_dbTable;

    /**
     * @param $dbTable
     * @return Zend_Db_Table_Abstract
     * @throws Exception
     */
    public function setDbTable($dbTable) {
        if (is_string($dbTable)) {
            $dbTable = new $dbTable ();
        }
        if (!$dbTable instanceof Zend_Db_Table_Abstract) {
            throw new Exception('Invalid table data gateway provided');
        }
        $this->_dbTable = $dbTable;
        return $dbTable;
    }

    /**
     * @return Zend_Db_Table_Abstract
     * @throws Exception
     */
    public function getDbTable() {
        if (null === $this->_dbTable) {
            $this->setDbTable('Ccsd_User_Models_DbTable_User');
        }

        return $this->_dbTable;
    }

    /**
     * Enregistre un nouveau compte utilisateur ou sauvegarde les modifications d'un existant
     * @param Ccsd_User_Models_User $user object Utilisateur
     * @param bool $forceInsert
     * @return int
     * @throws Exception
     */
    public function save(Ccsd_User_Models_User $user, $forceInsert = false) {

        // création compte
        if ((null === $user->getUid()) || ( $forceInsert === true)) {

            $data = array(
                'USERNAME' => $user->getUsername(),
                'PASSWORD' => $user->getPassword(),
                'EMAIL' => $user->getEmail(),
                'CIV' => $user->getCiv(),
                'LASTNAME' => $user->getLastname(),
                'FIRSTNAME' => $user->getFirstname(),
                'MIDDLENAME' => $user->getMiddlename(),
                'TIME_REGISTERED' => $user->getTime_registered(),
                'TIME_MODIFIED' => $user->getTime_modified(),
                'VALID' => $user->getValid()
            );

            // Le UID est déjà connu, pas d'autoincrément
            if ($forceInsert === true) {
                $data ['UID'] = $user->getUid();
            }

            $lastInsertId = $this->getDbTable()->insert($data);

            if ($forceInsert === true) {
                // $user->setUid($lastInsertId);
            } else {
                $user->setUid($lastInsertId);
            }

            $user->setFtp_home();
            $this->saveFtpHome($user);

            // Le UID est déjà connu, pas d'autoincrément
            if ($forceInsert === true) {
                return $user->getUid();
            }

            return (int) $lastInsertId; // UID de l'utilisateur ajouté
        } else {
            // modification compte
            $user->setTime_modified();
            $data = array(
                'UID' => $user->getUid(),
                'PASSWORD' => $user->getPassword(),
                'EMAIL' => $user->getEmail(),
                'CIV' => $user->getCiv(),
                'LASTNAME' => $user->getLastname(),
                'FIRSTNAME' => $user->getFirstname(),
                'MIDDLENAME' => $user->getMiddlename(),
                'TIME_MODIFIED' => $user->getTime_modified(),
                'VALID' => $user->getValid()
            );

            // 'USERNAME' => $user->getUsername(),
            // on ne met à jour le password que si l'utilisateur à rempli le
            // champ
            if (null == $user->getPassword()) {
                unset($data ['PASSWORD']);
            }

            if (null == $user->getValid()) {
                unset($data ['VALID']);
            }

            $result = $this->getDbTable()->update($data, array(
                'UID = ?' => $user->getUid()
            ));

            if (1 != $result) {
                // 0 rows affected: either the UID is gone (real failure) or the
                // UPDATE was a same-second no-op (MySQL reports 0 when the row's
                // data is already identical). Only the former is an error.
                return $this->uidExists((int)$user->getUid()) ? $user->getUid() : false;
            } else {
                return $user->getUid();
            }
        }
    }

    /**
     *
     * @param Ccsd_User_Models_User $user
     * @return boolean
     * @throws Exception
     */
    private function saveFtpHome(Ccsd_User_Models_User $user) {
        $data = array(
            'FTP_HOME' => $user->getFtp_home()
        );

        try {
            $result = $this->getDbTable()->update($data, array(
                'UID = ?' => $user->getUid()
            ));

            if (1 != $result) {
                return false;
            } else {
                return true;
            }
        } catch (Zend_Db_Adapter_Exception $e) {
            return false;
        }
    }

    /**
     * Sauvegarde le mot de passe de l'utilisateur
     * @param Ccsd_User_Models_User $user
     * @return int
     * @throws Exception
     */
    public function savePassword(Ccsd_User_Models_User $user) {
        $data = array(
            'UID' => $user->getUid(),
            'PASSWORD' => $user->getPassword(),
            'TIME_MODIFIED' => $user->getTime_modified()
        );

        return $this->getDbTable()->update($data, array(
            'UID = ?' => $user->getUid()
        ));
    }

    /**
     * Recherche un utilisateur par son UID
     * @param integer $uid
     * @param Ccsd_User_Models_User $user
     * @return Zend_Db_Table_Row_Abstract
     * @throws Exception
     */
    public function find($uid, Ccsd_User_Models_User $user = null) {

        $uid = (int) $uid;

        if (isset(self::$_cache[$uid])) {
            $cached = self::$_cache[$uid];
            if ($user !== null) {
                $user->setUid($cached['UID'])
                    ->setUsername($cached['USERNAME'])
                    ->setEmail($cached['EMAIL'])
                    ->setCiv($cached['CIV'])
                    ->setLastname($cached['LASTNAME'])
                    ->setFirstname($cached['FIRSTNAME'])
                    ->setMiddlename($cached['MIDDLENAME'])
                    ->setTime_registered($cached['TIME_REGISTERED'])
                    ->setTime_modified($cached['TIME_MODIFIED'])
                    ->setValid($cached['VALID']);
            }
            return (object) $cached;
        }

        $select = $this->getDbTable()->select()->where('UID = ?', $uid);

        $select->from($this->getDbTable(), ['UID',
            'USERNAME',
            'EMAIL',
            'CIV',
            'FIRSTNAME',
            'MIDDLENAME',
            'LASTNAME',
            'TIME_REGISTERED',
            'TIME_MODIFIED',
            'VALID']);

        $row = $this->getDbTable()->fetchRow($select);


        if (!isset($row) || 0 === count($row->toArray())) {
            return null;
        }

        if ($user !== null) {
            $user->setUid($row->UID)->setUsername($row->USERNAME)->setEmail($row->EMAIL)->setCiv($row->CIV)->setLastname($row->LASTNAME)->setFirstname($row->FIRSTNAME)->setMiddlename($row->MIDDLENAME);
            $user->setTime_registered($row->TIME_REGISTERED)->setTime_modified($row->TIME_MODIFIED)->setValid($row->VALID);
        }
        return $row;
    }

    /**
     * Cherche des logins à partir d'une adresse mail
     * @param string $email
     * @return NULL Zend_Db_Table_Rowset
     * @throws Exception
     */
    public function findLoginByEmail(string $email) :?Zend_Db_Table_Rowset {
        // MySQL refuses to compare the column with a value that it cannot store: no account can match
        if (!(new SupportedCharacters())->isValid($email)) {
            return null;
        }

        $select = $this->getDbTable()->select()->where('EMAIL = ?', $email)->order(array(
            'VALID DESC',
            'USERNAME ASC'
        ));

        $select->from($this->getDbTable(), array(
            'USERNAME',
            'TIME_REGISTERED',
            'VALID'
        ));

        $rows = $this->getDbTable()->fetchAll($select);

        if (! $rows) {
            return null;
        }

        return $rows;
    }

    /**
     * Returns the most recently modified VALID account matching the given email.
     *
     * When several valid accounts share the same email, the one with the most
     * recent TIME_MODIFIED is returned.
     *
     * @param string $email
     * @return array{UID: int, USERNAME: string, EMAIL: string, CIV: ?string, FIRSTNAME: ?string, LASTNAME: ?string}|null
     * @throws Exception
     */
    public function findMostRecentValidByEmail(string $email): ?array
    {
        $select = $this->getDbTable()->select()
            ->from($this->getDbTable(), ['UID', 'USERNAME', 'EMAIL', 'CIV', 'FIRSTNAME', 'LASTNAME'])
            ->where('EMAIL = ?', $email)
            ->where('VALID = ?', 1)
            ->order('TIME_MODIFIED DESC')
            ->limit(1);

        $row = $this->getDbTable()->fetchRow($select);

        if (!$row) {
            return null;
        }

        $data = $row->toArray();

        return [
            'UID' => (int)$data['UID'],
            'USERNAME' => (string)$data['USERNAME'],
            'EMAIL' => (string)$data['EMAIL'],
            'CIV' => isset($data['CIV']) ? (string)$data['CIV'] : null,
            'FIRSTNAME' => isset($data['FIRSTNAME']) ? (string)$data['FIRSTNAME'] : null,
            'LASTNAME' => isset($data['LASTNAME']) ? (string)$data['LASTNAME'] : null,
        ];
    }

    /**
     * UID of the most recently created account not activated yet (VALID = 0) using the given email,
     * whatever the application it was created in.
     */
    public function findMostRecentInactiveUidByEmail(string $email): ?int
    {
        $select = $this->getDbTable()->select()
            ->from($this->getDbTable(), ['UID'])
            ->where('EMAIL = ?', $email)
            ->where('VALID = ?', 0)
            ->order('UID DESC')
            ->limit(1);

        $row = $this->getDbTable()->fetchRow($select);

        return $row ? (int)$row['UID'] : null;
    }

    /**
     * Checks whether a username already exists, regardless of the VALID flag
     * (a username is globally unique in the CAS users table).
     *
     * @param string $username
     * @return bool
     * @throws Exception
     */
    public function usernameExists(string $username): bool
    {
        // MySQL refuses to compare the column with a value that it cannot store: no account can match
        if (!(new SupportedCharacters())->isValid($username)) {
            return false;
        }

        $select = $this->getDbTable()->select()
            ->from($this->getDbTable(), ['UID'])
            ->where('USERNAME = ?', $username)
            ->limit(1);

        return (bool)$this->getDbTable()->fetchRow($select);
    }

    /**
     * Returns the UIDs of every account currently using the given email, ordered
     * by UID so that callers picking the first match (e.g. to resolve which
     * duplicate account to attach to) get a deterministic result.
     * Comparison is delegated to MySQL (utf8mb3_general_ci: case- and
     * trailing-space-insensitive), consistently with the form validator.
     *
     * @return int[]
     */
    public function findUidsByEmail(string $email): array
    {
        $select = $this->getDbTable()->select()
            ->from($this->getDbTable(), ['UID'])
            ->where('EMAIL = ?', $email)
            ->order('UID ASC');

        $uids = [];

        foreach ($this->getDbTable()->fetchAll($select) as $row) {
            $uids[] = (int)$row['UID'];
        }

        return $uids;
    }

    /**
     * Checks whether an account with the given UID still exists.
     */
    public function uidExists(int $uid): bool
    {
        $select = $this->getDbTable()->select()
            ->from($this->getDbTable(), ['UID'])
            ->where('UID = ?', $uid)
            ->limit(1);

        return (bool)$this->getDbTable()->fetchRow($select);
    }

    /**
     * Trouve un utilisateur avec un compte actif, par son login, sinon renvoi
     * null
     *
     * @param string $username
     * @return null|Zend_Db_Table_Rowset_Abstract object:
     * @throws Exception
     */
    public function findByUsername($username) {
        $select = $this->getDbTable()->select()->from($this->getDbTable())->where('USERNAME = ?', $username)->where('VALID= ?', 1);
        return $this->getDbTable()->fetchAll($select);
    }


    /**
     * Account matching a username, whether it has been activated or not (VALID column), without its password
     *
     * @return array{UID: int|string, USERNAME: string, EMAIL: string, CIV: ?string, FIRSTNAME: ?string, MIDDLENAME: ?string, LASTNAME: ?string, VALID: int|string}|null
     */
    public function findByUsernameIncludingInactive(string $username): ?array
    {
        // MySQL refuses to compare the column with a value that it cannot store: no account can match
        if (!(new SupportedCharacters())->isValid($username)) {
            return null;
        }

        $table = $this->getDbTable();
        $select = $table->select()
            ->from($table, ['UID', 'USERNAME', 'EMAIL', 'CIV', 'FIRSTNAME', 'MIDDLENAME', 'LASTNAME', 'VALID'])
            ->where('USERNAME = ?', $username)
            ->limit(1);

        $row = $table->fetchRow($select);

        return $row === null ? null : $row->toArray();
    }

    /**
     * Validation status (VALID column) of an account, read from the database without any cache
     */
    public function findValidStatus(int $uid): ?int
    {
        $table = $this->getDbTable();
        $select = $table->select()->from($table, ['VALID'])->where('UID = ?', $uid);

        $row = $table->fetchRow($select);

        return $row === null ? null : (int)$row->VALID;
    }

    /**
     * Whether an account has been activated (VALID column), read from the database without any cache
     */
    public function isActive(int $uid): bool
    {
        return $this->findValidStatus($uid) === 1;
    }

    /**
     * Login of an account, read from the database without any cache
     * @return ?string null when the account does not exist
     */
    public function findUsername(int $uid): ?string
    {
        $table = $this->getDbTable();
        $select = $table->select()->from($table, ['USERNAME'])->where('UID = ?', $uid);

        $row = $table->fetchRow($select);

        return $row === null ? null : (string)$row->USERNAME;
    }

    /**
     * Current e-mail address of an account, read from the database without any cache
     * @return ?string null when the account does not exist
     */
    public function findEmail(int $uid): ?string
    {
        $table = $this->getDbTable();
        $select = $table->select()->from($table, ['EMAIL'])->where('UID = ?', $uid);

        $row = $table->fetchRow($select);

        return $row === null ? null : (string)$row->EMAIL;
    }

    /**
     * Trouve un utilisateur avec un compte actif ou pas, par son login ou UID, sinon renvoi
     * null
     *
     * @param string|int $info
     * @param bool $strict [true: active accounts only]
     * @return Zend_Db_Table_Rowset_Abstract
     * @throws Exception
     */
    public function findByUsernameOrUID($info, bool $strict = true): ?\Zend_Db_Table_Rowset_Abstract
    {
        $select = $this->getDbTable()->select()->where('USERNAME = ? OR UID = ?', $info);

        if ($strict) {
            $select->where('VALID = ?', 1);
        }

        $select->from($this->getDbTable(), ['UID',
            'USERNAME',
            'EMAIL',
            'CIV',
            'FIRSTNAME',
            'MIDDLENAME',
            'LASTNAME',
            'TIME_REGISTERED',
            'TIME_MODIFIED']);

        $rows = $this->getDbTable()->fetchAll($select);

        if (count($rows) === 0) {
            return null;
        }
        return $rows;
    }

    /**
     * @param string $username
     * @param string $password
     * @return null|Zend_Db_Table_Row_Abstract
     * @throws Exception
     */
    public function findByUsernamePassword($username, $password) {
        $user = new Ccsd_User_Models_User(array(
            'USERNAME' => $username,
            'PASSWORD' => $password
        ));
        $password = $user->getPassword();
        $username = $user->getUsername();

        $select = $this->getDbTable()->select()->where('USERNAME = ?', $username)->where('PASSWORD = ?', $password)->where('VALID= ?', 1);

        $select->from($this->getDbTable(), array(
            'UID',
            'USERNAME',
            'EMAIL',
            'CIV',
            'LASTNAME',
            'FIRSTNAME',
            'MIDDLENAME',
            'TIME_REGISTERED',
            'TIME_MODIFIED'
        ));
        $rows = $this->getDbTable()->fetchAll($select);

        if (0 == count($rows)) {
            return null;
        }

        return $rows->current();
    }

    /**
     * Active un compte selon son UID
     *
     * @param integer $uid
     * @return void true si succès | false si échec
     * @throws Zend_Db_Adapter_Exception
     */
    public function activateAccountByUid($uid) {
        $uid = intval(filter_var($uid, FILTER_SANITIZE_NUMBER_INT));

        $result = $this->getDbTable()->update(array(
            'VALID' => 1
                ), array(
            'UID = ?' => $uid,
            'VALID = ?' => 0
        ));

        if ($result != 1) {
            throw new Zend_Db_Adapter_Exception("Erreur lors de l'activation du compte. Echec de la requête.");
        }

        // cherche le username de l'utilisateur activé
        $userMapper = new Ccsd_User_Models_UserMapper ();
        $user = new Ccsd_User_Models_User ();

        $userResult = $userMapper->find($uid, $user);
        $user->setUsername($userResult->USERNAME);

        // ajoute quota FTP à l'utilisateur activé
        $ufq = new Ccsd_User_Models_UserFtpQuota(array(
            'username' => $user->getUsername()
        ));

        $result = $ufq->save();

        if ($result == false) {
            throw new Zend_Db_Adapter_Exception("Erreur lors de l'activation des quotas FTP du compte.");
        }
    }

    /**
     * Enregistre le changement d'identité d'un utilisateur
     *
     * @param int $fromUid
     * @param int $toUid
     * @param string $application
     * @param string $action
     *            [GRANTED|DENIED]
     * @return bool
     */
    static public function suLog($fromUid, $toUid, $action, $application = 'unknown') { //  Déplacer les arguments "$application" après les arguments sans valeur par défaut
        $db = new Ccsd_User_Models_DbTable_SuLog ();
        try {
            $data = array(
                'FROM_UID' => (int) $fromUid,
                'TO_UID' => (int) $toUid,
                'APPLICATION' => $application,
                'ACTION' => $action
            );

            return !empty($db->insert($data));
        } catch (Exception $e) {
            return false;
        }
    }

}
