<?php

class Episciences_Paper_ConflictsManager
{
    public const TABLE = T_PAPER_CONFLICTS;
    public const DEFAULT_MODE = 'object';

    /**
     * @param int $paperId
     * @param int | null $rvId
     * @return  Episciences_Paper_Conflict []
     */
    public static function findByPaperId(int $paperId, int $rvId = null): array
    {

        $oResult = [];

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()
            ->from(['c' => self::TABLE])
            ->join(['u' => T_USERS], 'u.UID = c.by', ['SCREEN_NAME'])
            ->join(['ur' => T_USER_ROLES], 'ur.UID = u.UID')
            ->where('paper_id = ?', $paperId);

        if ($rvId) {
            $sql->where('ur.RVID = ?', $rvId);
        }

        $sql->order('date DESC');

        $rows = $db->fetchAssoc($sql);

        foreach ($rows as $value) {
            $oResult[] = new Episciences_Paper_Conflict($value);
        }

        return $oResult;
    }

    /**
     * @param int $uid
     * @param string|null $answer
     * @param string $mode
     * @param int|null $paperId
     * @return array
     */
    public static function findByUidAndAnswer(int $uid, string $answer = null, string $mode = self::DEFAULT_MODE, int $paperId = null): array
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $rows = $db->fetchAll(self::findByUidAndAnswerQuery($uid, $answer, $paperId));

        if ($mode !== self::DEFAULT_MODE) {
            return $rows;
        }

        $oConflicts = [];

        foreach ($rows as $row) {
            $oConflicts [] = new Episciences_Paper_Conflict($row);
        }

        return $oConflicts;
    }

    /**
     * Document ids of every version of the papers of a journal for which the user gave this answer.
     * The answer is about the permanent paper id: it still applies once the first version is deleted.
     *
     * @param string $answer see Episciences_Paper_Conflict::AVAILABLE_ANSWER
     * @return list<int>
     */
    public static function findDocIdsByUidAndAnswer(int $uid, string $answer, int $rvId): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter() ?? throw new RuntimeException('No database adapter');
        $select = $db->select()
            ->distinct()
            ->from(['c' => self::TABLE], [])
            ->join(['p' => T_PAPERS], 'p.PAPERID = c.paper_id', ['DOCID'])
            ->where('c.`by` = ?', $uid)
            ->where('c.answer = ?', $answer)
            ->where('p.RVID = ?', $rvId);

        return array_values(array_map('intval', $db->fetchCol($select)));
    }

    /**
     * @return array [Episciences_Paper_Conflict]
     */
    public static function all(int $rvId = null): array
    {
        $conflicts = [];
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $sql = $db
            ->select()
            ->distinct()
            ->from(['pc' => self::TABLE])
            ->joinLeft(['p' => T_PAPERS], 'pc.paper_id = p.PAPERID', ['RVID'])
            ->where('p.RVID = ?', $rvId);

        $rows = $db->fetchAll($sql);

        if (empty($rows)) {
            return [];
        }

        foreach ($rows as $row) {
            $oConflict = new Episciences_Paper_Conflict($row);
            $conflicts [$row['RVID']][$oConflict->getPaperId()][] = $oConflict;
        }

        return !$rvId ? $conflicts : $conflicts[$rvId];
    }


    /**
     * @param int $uid
     * @param int $paperId
     * @return bool
     */
    public static function deleteByUidAndPaperId(int $uid, int $paperId): bool
    {
        if ($paperId < 1) {
            return false;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        return ($db->delete(self::TABLE, ['paper_id = ?' => $paperId, 'by' => $uid]) > 0);

    }

    /**
     * Deletes a conflict only if it belongs to the given paper
     * @param int $id conflict id
     * @param int $paperId PAPERID owning the conflict
     * @return bool
     */
    public static function deleteByIdAndPaperId(int $id, int $paperId): bool
    {
        if ($id < 1 || $paperId < 1) {
            return false;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        return ($db->delete(self::TABLE, ['cid = ?' => $id, 'paper_id = ?' => $paperId]) > 0);
    }

    /**
     * @param string $col
     * @param bool $distinct
     * @param array $option // default: answer = no (without conflicts)
     * @return array
     */
    public static function fetchSelectedCol(string $col, array $option = ['answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['no']], bool $distinct = true): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $sql = $db->select()
            ->from(self::TABLE, $col);

        if ($distinct) {
            $sql->distinct();
        }

        foreach ($option as $key => $val) {


            if (in_array($key, Episciences_Paper_Conflict::TABLE_COLONES)) {
                $key = $db->quoteIdentifier($key);
                $sql->where("$key = ?", $val);
            }

        }

        return $db->fetchCol($sql);

    }

    /**
     * @return Ccsd_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public static function getCoiForm(): \Ccsd_Form
    {

        $form = new Ccsd_Form();

        $form->setDecorators([[
            'ViewScript', [
                'viewScript' => '/coi/userconfirmation.phtml'
            ]],
            $form->getDecorator('FormRequired'),
        ]);


        $form->addElement('textarea', 'message', [
            'id' => 'coi-message',
            'label' => 'Commentaire facultatif',
            'tiny' => true,
            'class' => 'form-control',
            'rows' => '3',
            'validators' => [['StringLength', false, ['max' => MAX_INPUT_TEXTAREA]]]
        ]);


        $form->addElement(new Zend_Form_Element_Button([
            'name' => 'yes',
            'type' => 'submit'
        ]));

        Episciences_Csrf_Helper::addSessionTokenElement($form);

        return $form;


    }

    /**
     * @param int $cId : conflict ID
     * @return Episciences_Paper_Conflict|null
     */
    public static function findById(int $cId): ?Episciences_Paper_Conflict
    {

        $oResult = null;

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $sql = self::findQuery()->where('cid = ?', $cId);

        $row = $db->fetchRow($sql);

        if (!empty($row)) {
            $oResult = new Episciences_Paper_Conflict($row);
        }

        return $oResult;
    }

    /**
     * @return Zend_Db_Select
     */
    private static function findQuery(): \Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        return $db->select()
            ->from(['c' => self::TABLE])
            ->join(['u' => T_USERS], 'u.UID = c.by', ['SCREEN_NAME']);
    }

    /**
     * @param int $uid
     * @param string|null $answer
     * @param int|null $paperId
     * @return Zend_Db_Select
     */
    public static function findByUidAndAnswerQuery(int $uid, string $answer = null, int $paperId = null): Zend_Db_Select
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $sql = $db->select()
            ->from(self::TABLE)
            ->where("`by` = ?", $uid);

        if ($answer) {
            $sql->where('answer = ?', $answer);
        }

        if($paperId){
            $sql->where('paper_id = ?', $paperId);
        }

        return $sql;
    }

    /**
     * @param int $oldUid  // keeper UID
     * @param int $newUid // merger UID
     * @return int // affected rows
     */
    public static function updateRegistrant(int $oldUid = 0, int $newUid = 0): int
    {

        if ($oldUid === 0 || $newUid === 0) {
            return 0;
        }

        $values = [];
        $updatedRows = 0;

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $mergerConflicts = self::findByUidAndAnswer($oldUid, null, 'array');

        foreach ($mergerConflicts as $row) {
            $values[] = '(' . $row['cid'] . ',' . $row['paper_id'] . ',' . $newUid . ',' . $db->quote($row['answer']) . ',' . $db->quote($row['message']) . ',' . $db->quote($row['date']) . ')';
        }

        if (!empty($values)) {

            $where['`by` = ?'] = $oldUid;
            $db->delete(self::TABLE, $where);

            $sql = 'INSERT INTO ';
            $sql .= $db->quoteIdentifier(self::TABLE);
            $sql .= ' (';
            $sql .= $db->quoteIdentifier('cid');
            $sql .= ', ';
            $sql .= $db->quoteIdentifier('paper_id');
            $sql .= ', ';
            $sql .= $db->quoteIdentifier('by');
            $sql .= ', ';
            $sql .= $db->quoteIdentifier('answer');
            $sql .= ', ';
            $sql .= $db->quoteIdentifier('message');
            $sql .= ', ';
            $sql .= $db->quoteIdentifier('date');
            $sql .= ') VALUES ';
            $sql .= implode(',', $values);
            $sql .= ' AS new_row ON DUPLICATE KEY UPDATE ';
            $sql .= $db->quoteIdentifier('by');
            $sql .= ' = new_row.';
            $sql .= $db->quoteIdentifier('by');


            $statement = $db->prepare($sql);

            try {
                if ($statement->execute()) {
                    $updatedRows = $statement->rowCount();
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }


        return $updatedRows;
    }

}