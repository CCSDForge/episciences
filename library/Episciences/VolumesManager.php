<?php

use Episciences\Volume\DoiQueue;
use Episciences\Volume\DoiQueueManager;
use Episciences\Volume\ProceedingsValidator;

class Episciences_VolumesManager
{
    public const MAX_STRING_LENGTH = 1024;
    /** Conference fields, in display order, rendered inside the proceedings fieldset */
    public const PROCEEDINGS_FIELDS = [
        Episciences_Volume::VOLUME_CONFERENCE_NAME,
        Episciences_Volume::VOLUME_CONFERENCE_ACRONYM,
        Episciences_Volume::VOLUME_CONFERENCE_NUMBER,
        Episciences_Volume::VOLUME_CONFERENCE_THEME,
        Episciences_Volume::VOLUME_CONFERENCE_LOCATION,
        Episciences_Volume::VOLUME_CONFERENCE_START_DATE,
        Episciences_Volume::VOLUME_CONFERENCE_END_DATE,
    ];
    /** Option of the form ViewScript decorator carrying the DOI row data */
    public const PROCEEDINGS_DOI_VIEW_OPTION = 'proceedingsDoi';
    public const MAX_STRING_LENGTH_VOL_NUM = 20;

    /**
     * Retourne la liste des volumes
     * @param array|null $options
     * @param bool $toArray
     * @return array
     */
    public static function getList(array $options = null, $toArray = false)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $select = $db->select()->from(T_VOLUMES)->order('POSITION ASC');
        if ($options) {
            foreach ($options as $cmd => $params) {
                if (is_array($params) && $cmd === 'limit' && count($params) === 2) {
                    $select->limit($params[0], $params[1]);
                } else {
                    $select->$cmd($params);
                }
            }
        } else {
            $select->where('RVID = ?', RVID);
        }
        $result = $db->fetchAll($select);

        $volumes = [];

        foreach ($result as $volume) {
            Episciences_VolumesAndSectionsManager::dataProcess($volume, 'decode');
            $oVolume = new Episciences_Volume($volume);
            $volumes[$oVolume->getVid()] = ($toArray) ? $oVolume->toArray() : $oVolume;
        }

        return $volumes;
    }

    /**
     * Charge les paramètres pour une liste de volumes en une seule requête
     * @param Episciences_Volume[] $volumes
     * @return void
     */
    public static function loadSettingsForVolumes(array $volumes): void
    {
        if (empty($volumes)) {
            return;
        }

        $vids = array_map(fn($volume) => $volume->getVid(), $volumes);

        if (empty($vids)) {
            return;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()
            ->from(T_VOLUME_SETTINGS, ['VID', 'SETTING', 'VALUE'])
            ->where('VID IN (?)', $vids);

        try {
            $results = $db->fetchAll($select);

            $settingsByVid = [];
            foreach ($results as $row) {
                $settingsByVid[$row['VID']][$row['SETTING']] = $row['VALUE'];
            }

            foreach ($volumes as $volume) {
                $vid = $volume->getVid();
                if (isset($settingsByVid[$vid])) {
                    $volume->setSettings($settingsByVid[$vid]);
                } else {
                    $volume->setSettings([]);
                }
            }
        } catch (Exception $e) {
            trigger_error("Error loading volume settings: " . $e->getMessage(), E_USER_WARNING);
        }
    }

    /**
     * Batch-loads editors for all given volumes in a single SQL query,
     * replacing N per-volume USER_ASSIGNMENT queries with one.
     *
     * @param Episciences_Volume[] $volumes  Array keyed by VID
     */
    public static function loadEditorsForVolumes(array $volumes, bool $active = true): void
    {
        if (empty($volumes)) {
            return;
        }

        $rows = self::fetchVolumeEditorRows(array_keys($volumes));
        $groupedRows = self::groupAssignmentRowsByVid($rows, $active);
        $uids = self::extractUniqueUids($groupedRows);
        self::preloadUserCaches($uids);
        $editorsByVid = self::buildEditorsByVid($groupedRows);

        foreach ($volumes as $vid => $volume) {
            $volume->setEditors($editorsByVid[$vid] ?? []);
            $volume->markEditorsLoaded($active);
        }
    }

    /**
     * Groups raw assignment rows by VID, applying the active filter.
     * Mirrors Volume::loadEditors() deduplication: last row for same (vid, uid) wins.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<int, array<string, mixed>>>  [vid => [uid => row]]
     */
    private static function groupAssignmentRowsByVid(array $rows, bool $active): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            if ($active && $row['STATUS'] !== Episciences_User_Assignment::STATUS_ACTIVE) {
                continue;
            }
            $vid = (int) $row['ITEMID'];
            $uid = (int) $row['UID'];
            $grouped[$vid][$uid] = $row;
        }
        return $grouped;
    }

    /**
     * @param int[] $vids
     * @return array<int, array<string, mixed>>
     */
    private static function fetchVolumeEditorRows(array $vids): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // the latest assignment of each editor to each volume (highest ID: two assignments can have the same date)
        $subquery = $db->select()
            ->from(T_ASSIGNMENTS, ['LAST_ID' => new Zend_Db_Expr('MAX(ID)')])
            ->where('ITEM = ?', Episciences_User_Assignment::ITEM_VOLUME)
            ->where('ITEMID IN (?)', $vids)
            ->where('ROLEID = ?', Episciences_User_Assignment::ROLE_EDITOR)
            ->group(['ITEMID', 'UID']);

        $roles = [
            Episciences_Acl::ROLE_GUEST_EDITOR,
            Episciences_Acl::ROLE_EDITOR,
            Episciences_Acl::ROLE_CHIEF_EDITOR,
        ];

        $select = $db->select()
            ->from(['a' => T_ASSIGNMENTS], ['UID', 'STATUS', 'WHEN', 'ITEMID'])
            ->joinUsing(T_USERS, 'UID', [])
            ->join(['b' => $subquery], 'a.ID = b.LAST_ID', [])
            ->join(['ur' => T_USER_ROLES], 'ur.UID = a.UID')
            ->where('ur.ROLEID IN (?)', $roles)
            ->where('ur.RVID = ?', RVID);

        try {
            return $db->fetchAll($select);
        } catch (Exception $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
            return [];
        }
    }

    /**
     * Extracts all unique UIDs across all grouped rows.
     *
     * @param array<int, array<int, array<string, mixed>>> $groupedRows  [vid => [uid => row]]
     * @return int[]
     */
    private static function extractUniqueUids(array $groupedRows): array
    {
        $uids = [];
        foreach ($groupedRows as $rows) {
            foreach (array_keys($rows) as $uid) {
                $uids[$uid] = true;
            }
        }
        return array_keys($uids);
    }

    /**
     * Batch-fetches T_USERS and T_UTILISATEURS for the given UIDs and
     * pre-populates the per-request caches used by findWithCAS().
     *
     * @param int[] $uids
     */
    private static function preloadUserCaches(array $uids): void
    {
        if (empty($uids)) {
            return;
        }

        foreach (self::batchFetchLocalUsers($uids) as $row) {
            Episciences_User::setStaticCache((int) $row['UID'], $row);
        }
    }

    /**
     * @param int[] $uids
     * @return array<int, array<string, mixed>>
     */
    private static function batchFetchLocalUsers(array $uids): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        try {
            return $db->fetchAll($db->select()->from(T_USERS, '*')->where('UID IN (?)', $uids));
        } catch (Exception $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
            return [];
        }
    }

    /**
     * @param array<int, array<int, array<string, mixed>>> $groupedRows  [vid => [uid => row]]
     * @return array<int, array<int, Episciences_Editor>>  [vid => [uid => editor]]
     */
    private static function buildEditorsByVid(array $groupedRows): array
    {
        $editorsByVid = [];
        foreach ($groupedRows as $vid => $rows) {
            foreach ($rows as $uid => $row) {
                $editor = self::createEditorFromRow($uid, $row);
                if ($editor !== null) {
                    $editorsByVid[$vid][$uid] = $editor;
                }
            }
        }
        return $editorsByVid;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function createEditorFromRow(int $uid, array $row): ?Episciences_Editor
    {
        $editor = new Episciences_Editor();
        try {
            $editor->find($uid);
        } catch (Zend_Db_Statement_Exception $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
            return null;
        }
        $editor->setWhen($row['WHEN']);
        $editor->setStatus($row['STATUS']);
        return $editor;
    }

    /**
     * Renvoie le formulaire d'assignation de rédacteurs à un volume
     * @param null $currentEditors
     * @return bool|array ['form' => Ccsd_Form, 'unavailableEditors' => array]
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public static function getEditorsForm($currentEditors = null)
    {
        $translator = Zend_Registry::get('Zend_Translate');

        // Passer les param par défaut (currentEditors)
        $editors = Episciences_Review::getEditors(false) + Episciences_Review::getGuestEditors();

        if ($editors) {

            $form = new Ccsd_Form();
            $form->setAction((new Episciences_View_Helper_Url())->url(['controller' => 'volume', 'action' => 'saveeditors']));

            // Filtrer les résultats
            $form->addElement(new Zend_Form_Element_Text([
                'name' => 'filter',
                'class' => 'form-control',
                'style' => 'margin-bottom: 10px',
                'placeholder' => Zend_Registry::get('Zend_Translate')->translate('Rechercher un rédacteur')
            ]));

            // Checkbox
            $options = [];
            $unavailableEditors = [];
            foreach ($editors as $uid => $editor) {
                $class = ($editor->isGuestEditor()) ? 'grey glyphicon glyphicon-star' : 'lightergrey glyphicon glyphicon-user';
                $type = ($editor->isGuestEditor()) ? ucfirst($translator->translate(Episciences_Acl::ROLE_GUEST_EDITOR)) : ucfirst($translator->translate(Episciences_Acl::ROLE_EDITOR));
                $icon = '<span class="' . $class . '" style="margin-right:10px"></span>';
                $icon = '<span style="cursor: pointer" data-toggle="tooltip" title="' . $type . '">' . $icon . '</span>';

                // Check availability
                $isAvailable = Episciences_UsersManager::isEditorAvailable($uid, RVID);

                $label = $icon . $editor->getFullname();

                if (!$isAvailable) {
                    $unavailableEditors[] = $uid;
                    // Translate to "unavailable" for English, "Indisponible" for French
                    $unavailableText = $translator->translate('unavailable');
                    $unavailableLabel = ' <span class="unavailable-badge">' . $unavailableText . '</span>';
                    $label .= $unavailableLabel;
                }

                $options[$uid] = $label;
            }

            $form->addElement(new Ccsd_Form_Element_MultiCheckbox([
                'name' => 'editors',
                'escape' => false,
                'multiOptions' => $options,
                'separator' => '<br/>',
                'decorators' => ['ViewHelper', ['HtmlTag', ['tag' => 'div', 'class' => 'editors-list']]]
            ]));

            if (is_array($currentEditors)) {
                $form->populate(['editors' => array_keys($currentEditors)]);
            }

            // Bouton de validation
            $form->addElement(new Zend_Form_Element_Button([
                'name' => 'submit',
                'type' => 'submit',
                'class' => 'btn btn-primary',
                'label' => 'Valider',
                'decorators' => [['HtmlTag', ['tag' => 'div', 'openOnly' => true, 'class' => 'control-group']], 'ViewHelper']
            ]));

            // Bouton d'annulation
            $form->addElement(new Zend_Form_Element_Button([
                'name' => 'cancel',
                'class' => 'btn btn-default',
                'label' => 'Annuler',
                'onclick' => 'closeResult()',
                'decorators' => ['ViewHelper', ['HtmlTag', ['tag' => 'div', 'closeOnly' => true]]]
            ]));

            return [
                'form' => $form,
                'unavailableEditors' => $unavailableEditors
            ];
        }

        return false;
    }

    /**
     * @Deprecated. Use Episciences_VolumesAndSectionsManager::sort
     * @param $params
     * @return bool
     * @throws Zend_Db_Adapter_Exception
     */
    public static function sort($params): bool
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()
            ->from(T_VOLUMES, 'COUNT(VID) AS results')
            ->where('RVID = ?', RVID);


        if ((int)$db->fetchOne($select) < 1) {
            return false;
        }

        // Si c'est bien le cas, on update les positions
        foreach ($params['sorted'] as $i => $volume) {
            preg_match("#volume_(.*)#", $volume, $matches);
            if (empty($matches)) {
                continue;
            }
            $vid = $matches[1];
            $to = $i + 1;

            // Update position du volume déplacé
            $db->update(T_VOLUMES, ['POSITION' => $to], ['VID = ?' => $vid]);
        }

        return true;
    }

    /**
     * Supprime un volume
     * @param int $id
     * @return bool
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public static function delete(int $id): bool
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $docIds = array_keys(self::getAssignedPapers($id));

        if (count($docIds)) { // Si des articles sont rattachés à ce volume, on empêche sa suppression
            $str = '(#' . implode(';#', $docIds) . ')';
            $str = sprintf(Zend_Registry::get('Zend_Translate')->translate('Des articles %s ont déjà été publiés dans ce volume.'), $str);
            echo $str;
            return false;
        }

        // Récupération de l'id de position pour MAJ des autres volumes
        $select = $db->select()->from(T_VOLUMES)->where('VID = ?', $id);
        $data = $select->query()->fetch();

        if (!$data) {
            return false;
        }

        $position = $data['POSITION'];
        $rvId = $data['RVID'];

        // Démarrer une transaction
        $db->beginTransaction();

        try {
            // 1. Suppression des assignations liées au volume
            Episciences_User_AssignmentsManager::removeAssignment([
                'ITEM = ?' => Episciences_User_Assignment::ITEM_VOLUME,
                'ITEMID = ?' => $id,
                'RVID = ?' => $rvId
            ]);

            // 2. Suppression du volume
            $deleted = $db->delete(T_VOLUMES, 'VID = ' . $id);
            if (!$deleted) {
                throw new Exception("Unable to delete volume " . $id);
            }

            // 3. Mise à jour de l'id de position des autres volumes
            $db->update(
                T_VOLUMES,
                ['POSITION' => new Zend_DB_Expr('POSITION-1')],
                ['RVID = ?' => $rvId, 'POSITION > ?' => $position]
            );

            // 4. Suppression des paramètres du volume
            $db->delete(T_VOLUME_SETTINGS, 'VID = ' . $id);



            // 5. Suppression des metadatas du volume (SQL)
            $hasDeletedMetadatas = $db->delete(T_VOLUME_METADATAS, 'VID = ' . $id);

            // 6. Suppression de la file pour le volume
            $db->delete(T_DOI_QUEUE_VOLUMES, 'VID = ' . $id);
            Episciences_VolumeProceeding::deleteByVid($id);

            // Valider transaction
            $db->commit();

        } catch (Exception $e) {
            //Annuler la transaction en cas d'erreur
            $db->rollBack();
            trigger_error("Error deleting volume: " . $e->getMessage(), E_USER_WARNING);
            return false;
        }

        // 7. Suppression des fichiers de metadatas du volume
        if ($hasDeletedMetadatas) {
            try {
                self::deleteVolumeMetadataFiles($id);
            } catch (InvalidArgumentException|RuntimeException $e) {
                trigger_error($e->getMessage(), E_USER_WARNING);
            }
        }

        // 8. Suppression de la grille de notation liée au volume (si elle existe)
        $file = 'grid_' . $id . '.xml';
        if (Episciences_GridsManager::gridExists($file)) {
            Episciences_GridsManager::delete($file);
        }

        // Enqueue Next.js cache revalidation for deleted volume
        $journal = Episciences_ReviewsManager::find($rvId);
        if ($journal !== false) {
            $rvcode = $journal->getCode();
            \Episciences\Next\RevalidationService::enqueueTags($rvcode, [
                "volume-{$id}",
                "volumes-{$rvcode}",
            ]);
        }

        return true;
    }

    private static function getAssignedPapers(int $vid): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = self::isPapersInVolumeQuery($vid, ['st.DOCID']);
        return $db->fetchAssoc($select);
    }

    /**
     * @param int $vid
     * @param array $fields
     * @param int|null $rvid Journal to scope the lookup to; falls back to the global RVID constant when null
     * @return Zend_Db_Select
     */
    private static function isPapersInVolumeQuery(int $vid, array $fields = ['COUNT(st.DOCID)'], ?int $rvid = null): \Zend_Db_Select
    {
        //Prise en compte des volumes secondaires git #169
        return Episciences_PapersManager::getVolumesQuery($fields, $rvid)
            ->where("st.VID = ? OR vpt.VID = ?", $vid);
    }

    /**
     * Retourne les valeurs par défaut du formulaire de gestion de volume
     * @param $volume Episciences_Volume
     * @return array
     * @throws Zend_Exception
     */
    public static function getFormDefaults(Episciences_Volume $volume): array
    {
        $defaults = array_merge(
            self::volumeTitleToTextArray($volume->preProcess($volume->getTitles(), Episciences_Volume::MARKDOWN_TO_HTML)),
            self::volumeDescriptionToTextareaArray($volume->preProcess($volume->getDescriptions(), Episciences_Volume::MARKDOWN_TO_HTML))
        );

        foreach ($volume->getSettings() as $setting => $value) {
            $defaults[$setting] = $value;
        }

        return $defaults;
    }

    private static function volumeTitleToTextArray(?array $titles): array
    {
        $output = [];
        if (empty($titles)) {
            return $output;
        }

        foreach ($titles as $lang => $value) {
            $output["title_$lang"] = $value;
        }

        return $output;
    }

    private static function volumeDescriptionToTextareaArray(?array $descriptions): array
    {
        $output = [];
        if (empty($descriptions)) {
            return $output;
        }

        foreach ($descriptions as $lang => $value) {
            $output["description_$lang"] = $value;
        }

        return $output;
    }





    /**
     * Retourne le formulaire de gestion d'un volume
     * @param string $referer
     * @param Episciences_Volume|null $volume
     * @param bool $hasPublishedPapers Whether the volume contains published papers (STATUS = 16) - disables title editing if true
     * @param DoiQueue|null $doiQueue queue entry of the volume DOI when already read, looked up otherwise
     * @return Ccsd_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     * @throws Zend_Validate_Exception
     */
    public
    static function getForm(string $referer = '', ?Episciences_Volume $volume = null, bool $hasPublishedPapers = false, ?DoiQueue $doiQueue = null): \Ccsd_Form
    {
        if (empty($referer)) {
            $referer = PREFIX_URL . 'volume/list';
        }

        $form = new Ccsd_Form;
        $form->setAttrib('class', 'form-horizontal');
        $form->addElementPrefixPath(
            'Episciences_Form_Validate', // Préfixe de la classe (Episciences_Form_Validate)
            'Episciences/Form/Validate', // Chemin relatif au répertoire de la librairie
            'validate'                   // Type (Validateur)
        );
        $form->setDecorators([
            ['ViewScript', [
                'viewScript' => '/volume/form.phtml',
                'referer' => $referer,
                'value' => ''
            ]
            ],
            'FormTinymce',
            'FormCss',
            'FormJavascript'
        ]);
        $form->getDecorator('ViewScript')->setOption(
            self::PROCEEDINGS_DOI_VIEW_OPTION,
            self::getProceedingsDoiViewData($volume, self::getJournalDoiPrefix(), null, null, $doiQueue)
        );

        $languages = Episciences_Tools::getLanguages();
        foreach ($languages as $languageCode => $language) {

            // Nom du volume
            $titleElementOptions = [
                'label' => 'Nom (' . $language . ')',
                'maxlength' => self::MAX_STRING_LENGTH,
                'required' => true,
            ];

            // Disable title field if volume has published papers
            if ($hasPublishedPapers) {
                $titleElementOptions['readonly'] = 'readonly';
                $titleElementOptions['class'] = 'readonly-field';
                $titleElementOptions['title'] = Zend_Registry::get('Zend_Translate')->translate('Le nom du volume ne peut pas être modifié car des articles publiés sont déjà associés à ce volume');
            }

            $form->addElement('text', Episciences_Volume::VOLUME_PREFIX_TITLE . $languageCode, $titleElementOptions);

            $form->addElement('textarea', Episciences_Volume::VOLUME_PREFIX_DESCRIPTION . $languageCode, [
                'label' => 'Description (' . $language . ')',
                'tiny' => true,
                'rows' => 5,
                'maxlength' => self::MAX_STRING_LENGTH,
            ]);
        }


        // Référence bibliographique du volume
        $form->addElement('text', 'bib_reference', [
            'label' => 'Référence bibliographique du volume',
            'value' => ($volume !== null) ? $volume->getBib_reference() : '',
            'placeholder' => Zend_Registry::get('Zend_Translate')->translate('Référence bibliographique du volume'),
            'style' => 'width:300px; margin-top: 15px;',
            'maxlength' => self::MAX_STRING_LENGTH,
            'validators' => [
                [new Zend_Validate_StringLength(['max' => self::MAX_STRING_LENGTH])]
            ],
        ]);
        $form->addElement('text', 'num', [
            'label' => 'Numéro du volume',
            'placeholder' => Zend_Registry::get('Zend_Translate')->translate('Numéro du volume'),
            'value' => ($volume !== null) ? $volume->getVol_num() : "",
            //'required' => true,
            'maxlength' => self::MAX_STRING_LENGTH_VOL_NUM,
            'style' => 'width:300px;position: static;',
            'description' => sprintf(Zend_Registry::get('Zend_Translate')->translate('%u caractères maximum'), self::MAX_STRING_LENGTH_VOL_NUM),
            'filters' => ['StringTrim', 'StripTags'],
            'validators' => [
                [new Zend_Validate_StringLength(['max' => self::MAX_STRING_LENGTH_VOL_NUM])],
            ],
        ]);

        $form->addElement('text', 'year', [
            'label' => 'Année du volume',
            'value' => ($volume !== null) ? $volume->getVol_year() : '',
            // 'required' => true,
            'style' => 'width:300px;position: static;',
            'attribs' => [
                'placeholder' => Zend_Registry::get('Zend_Translate')->translate('Exemple : 2024 ou 2024-2025')
            ],
            'description' => sprintf(
                Zend_Registry::get('Zend_Translate')->translate('Format : AAAA ou AAAA-AAAA, entre %s et %s'),
                Episciences_Form_Validate_VolumeYear::MIN_YEAR,
                (int)date('Y') + 5
            ),
            'validators' => [
                [
                    'validator' => 'VolumeYear',
                ],
            ],
        ]);
        // Statut du volume
        $form->addElement('select', 'status', [
            'label' => 'Statut',
            'multioptions' => [0 => 'Fermé', 1 => 'Ouvert'],
            'value' => 1,
            'style' => 'width:300px'
        ]);


        // Volume en cours
        $form->addElement('select', 'current_issue', [
            'label' => 'Volume en cours',
            'multioptions' => [0 => 'Non', 1 => 'Oui'],
            'value' => 0,
            'style' => 'width:300px'
        ]);

        // Volume spécial
        $form->addElement('select', 'special_issue', [
            'label' => 'Volume spécial',
            'multioptions' => [0 => 'Non', 1 => 'Oui'],
            'value' => 0,
            'style' => 'width:300px'
        ]);

        self::getProceedingForm($form, $volume);

        Episciences_Csrf_Helper::addSessionTokenElement($form);
        // The form script wraps each element in a row, hide the one of the token
        $form->getElement('csrf_token')->setAttrib('data-none', true);

        return $form;
    }

    public
    static function getProceedingForm(Ccsd_Form $form, Episciences_Volume $volume = null): \Ccsd_Form
    {
        // Acte de conferences
        $checkboxDecorators = [
            ['Label', ['placement' => 'APPEND']],
            'Description',
            'ViewHelper',
            ['HtmlTag', ['tag' => 'div', 'class' => 'col-md-9 col-md-offset-3']],
            ['Errors', ['placement' => 'APPEND']]
        ];
        $form->addElement('checkbox', Episciences_Volume::VOLUME_IS_PROCEEDING, [
            'label' => 'Actes de conférences',
            'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
            'value' => 0,
            'decorators' => $checkboxDecorators,
            'aria-controls' => 'conference-fields',
        ]);

        // Rendered by volume/proceedings_fieldset.phtml; maximum lengths from the Crossref schema
        $stringLength = static fn(int $max, int $min = 0): array => [new Zend_Validate_StringLength(['min' => $min, 'max' => $max])];
        $isoDate = new Zend_Validate_Callback(static function ($value): bool {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$value);
            return $date !== false && $date->format('Y-m-d') === $value;
        });
        $isoDate->setMessage("La date n'est pas valide.", Zend_Validate_Callback::INVALID_VALUE);
        $fields = [
            Episciences_Volume::VOLUME_CONFERENCE_NAME => ['label' => 'Nom de la conférence', 'validators' => $stringLength(512, 3)],
            Episciences_Volume::VOLUME_CONFERENCE_ACRONYM => ['label' => 'Acronyme de la conférence', 'validators' => $stringLength(127)],
            Episciences_Volume::VOLUME_CONFERENCE_NUMBER => ['label' => 'Numéro de la conférence', 'validators' => [new Zend_Validate_Digits(), ...$stringLength(15)]],
            Episciences_Volume::VOLUME_CONFERENCE_THEME => ['label' => 'Thème de la conférence', 'validators' => $stringLength(255)],
            Episciences_Volume::VOLUME_CONFERENCE_LOCATION => ['label' => 'Lieu de la conférence', 'validators' => $stringLength(255, 2)],
            Episciences_Volume::VOLUME_CONFERENCE_START_DATE => ['label' => 'Date de début de la conférence', 'validators' => [$isoDate]],
            Episciences_Volume::VOLUME_CONFERENCE_END_DATE => ['label' => 'Date de fin de la conférence', 'validators' => [clone $isoDate]],
        ];

        foreach ($fields as $name => $options) {
            $form->addElement('text', $name, $options + ['filters' => ['StringTrim']]);
        }

        return $form;
    }

    /**
     * Data of the proceedings DOI row (volume/doi_proceedings_row.phtml).
     *
     * @param string|null $postedSuffix suffix posted with a refused form, shown again unless the DOI is locked
     * @param DoiQueue|null $doiQueue queue entry of the volume DOI when already read, looked up otherwise
     * @return array{prefix: string, suffix: string, status: string, locked: bool, doi: string, vid: int|null, error: string|null, canEditDoiSettings: bool}
     */
    public static function getProceedingsDoiViewData(?Episciences_Volume $volume, string $doiPrefix, ?string $postedSuffix = null, ?string $error = null, ?DoiQueue $doiQueue = null): array
    {
        $vid = $volume !== null && $volume->getVid() ? (int)$volume->getVid() : null;
        $status = match (true) {
            $vid === null => DoiQueue::STATUS_NOT_ASSIGNED,
            $doiQueue !== null => $doiQueue->getStatus(),
            default => DoiQueueManager::findByVid($vid)->getStatus(),
        };
        $locked = DoiQueue::isLockedStatus($status);
        $storedDoi = $volume !== null ? (string)$volume->getSetting(Episciences_Volume::VOLUME_CONFERENCE_DOI) : '';

        return [
            'prefix' => $doiPrefix !== '' ? ProceedingsValidator::buildDoiStart($doiPrefix, RVCODE) : '',
            'suffix' => ($locked || $postedSuffix === null) ? ProceedingsValidator::extractDoiSuffix($storedDoi) : $postedSuffix,
            'status' => $status,
            'locked' => $locked,
            'doi' => $storedDoi,
            'vid' => $vid,
            'error' => $error,
            'canEditDoiSettings' => Episciences_Auth::isRoot(),
        ];
    }

    /**
     * DOI prefix of the current journal, empty when it has none.
     */
    public static function getJournalDoiPrefix(): string
    {
        try {
            return (string)Zend_Registry::get('reviewSettingsDoi')->getDoiPrefix();
        } catch (Zend_Exception) {
            return '';
        }
    }

    /**
     * Retourne le formulaire de gestion d'une metadata
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     * @throws Zend_Validate_Exception
     */
    public
    static function getMetadataForm(): \Ccsd_Form
    {
        $form = new Ccsd_Form;
        $form->setAttrib('class', 'form-horizontal');
        $form->setAttrib('data-submission', 'false');

        $lang = ['class' => 'Episciences_Tools', 'method' => 'getLanguages'];
        $reqLang = ['class' => 'Episciences_Tools', 'method' => 'getRequiredLanguages'];

        // Contenu temporaire
        $form->addElement('hidden', 'mTmpData');

        // Nom du volume
        $form->addElement(new Ccsd_Form_Element_MultiTextSimpleLang([
            'name' => 'mTitle',
            'label' => 'Nom',
            'populate' => $lang,
            'validators' => [new Ccsd_Form_Validate_RequiredLang(['populate' => $reqLang])],
            'required' => true,
            'display' => Ccsd_Form_Element_MultiText::DISPLAY_ADVANCED
        ]));

        // Contenu
        $form->addElement('MultiTextAreaLang', 'mContent', [
            'label' => 'Contenu',
            'populate' => $lang,
            'tiny' => true,
            'rows' => 5,
            'display' => Ccsd_Form_Element_MultiText::DISPLAY_ADVANCED
        ]);

        // Fichier
        $form->addElement('file', 'mFile', [
            'label' => 'Fichier',
            'valueDisabled' => true,
            'maxFileSize' => MAX_FILE_SIZE,
            'validators' => [
                'Count' => [false, 1],
                'Size' => [false, MAX_FILE_SIZE]]]);

        $form->addElement('hidden', 'mFileData');

        return $form;

    }

    /**
     * @param int $vid
     * @return bool
     */
    public
    static function isPublishedPapersInVolume(int $vid): bool
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = self::isPapersInVolumeQuery($vid);
        $select->where('STATUS = ?', Episciences_Paper::STATUS_PUBLISHED);
        return (int)$db->fetchOne($select) > 0;
    }

    /**
     * Save or update paper positions in a Volume
     * @param $vid
     * @param $paper_positions
     */
    public
    static function savePaperPositionsInVolume($vid, $paper_positions)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $sql = 'INSERT INTO ' . $db->quoteIdentifier(T_VOLUME_PAPER_POSITION) . ' (`VID`, `PAPERID`, `POSITION`) VALUES ';

        $values = [];

        foreach ($paper_positions as $position => $paperId) {

            if (!is_numeric($paperId) || !is_numeric($position)) {
                continue;
            }

            $values[] = '(' . $db->quote((int)$vid) . ',' . $db->quote((int)$paperId) . ',' . $db->quote($position) . ')';
        }

        if ($values) {
            try {
                $db->query($sql . implode(', ', $values) . ' AS new_row ON DUPLICATE KEY UPDATE POSITION=new_row.POSITION');
            } catch (Exception $e) {
                trigger_error($e->getMessage(), E_USER_WARNING);
            }

            // Enqueue Next.js cache revalidation for reordered papers
            $rvcode = defined('RVCODE') ? RVCODE : null;
            if ($rvcode !== null) {
                \Episciences\Next\RevalidationService::enqueueTag($rvcode, "volume-{$vid}");
            }
        }
    }

    /**
     * load paper positions
     * @param int $vid
     * @return array ['DOCID' => 'POSITION]
     */
    public
    static function loadPositionsInVolume(int $vid = 0): array
    {
        try {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $select = $db->select()
                ->from(T_VOLUME_PAPER_POSITION, ['PAPERID', 'POSITION']);

            if (!empty($vid)) {
                $select->where('VID = ?', $vid);
            }

            $select->order('POSITION ASC');

            $res = $db->fetchPairs($select);

        } catch (Exception $exception) {
            $res = [];
        }
        return $res;
    }

    public
    static function translateVolumeKey(string $volumeKey, string $language = null, bool $force = true): string
    {
        $vId = (int)filter_var($volumeKey, FILTER_SANITIZE_NUMBER_INT);

        if (!$vId) {
            return '';
        }

        $volume = self::find($vId);

        if (!$language) {
            $language = Episciences_Tools::getLocale();
        }

        if (!$volume) {
            try {
                return $force ? $volumeKey . ' [ ' . Zend_Registry::get('Zend_Translate')->translate("Ce volume a été supprimé") . ' ]' : '';
            } catch (Zend_Exception $e) {
                trigger_error($e->getMessage());
                return '';
            }
        }

        return $volume->getNameKey($language, $force);
    }

    public static function find($vid, int $rvid = 0): Episciences_Volume|bool
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $select = $db->select()->from(T_VOLUMES)->where('VID = ?', $vid);
        if ($rvid !== 0) {
            $select->where('RVID = ?', $rvid);
        }
        $volume = $db->fetchRow($select);

        if (empty($volume)) {
            return false;
        }

        Episciences_VolumesAndSectionsManager::dataProcess($volume, 'decode');

        $oVolume = new Episciences_Volume($volume);
        $oVolume->loadSettings();
        $oVolume->loadMetadatas();

        return $oVolume;
    }

    public static function revertVolumeDescriptionToTextareaArray(?array $input): ?array
    {
        $output = [];
        if (empty($input)) {
            return null;
        }
        foreach ($input as $key => $value) {
            if (str_starts_with($key, Episciences_Volume::VOLUME_PREFIX_DESCRIPTION)) {
                $lang = substr($key, strlen(Episciences_Volume::VOLUME_PREFIX_DESCRIPTION));
                $output[$lang] = $value;
            }
        }

        return $output;
    }

    public static function revertVolumeTitleToTextArray(?array $input): ?array
    {
        $output = [];
        if (empty($input)) {
            return null;
        }
        foreach ($input as $key => $value) {
            if (str_starts_with($key, Episciences_Volume::VOLUME_PREFIX_TITLE)) {
                $lang = substr($key, strlen(Episciences_Volume::VOLUME_PREFIX_TITLE));
                $output[$lang] = $value;
            }
        }

        return $output;
    }


    /**
     * @param int $vid
     * @return bool
     */
    private static function isPapersInVolume(int $vid): bool
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = self::isPapersInVolumeQuery($vid);
        return (int)$db->fetchOne($select) > 0;
    }

    /**
     * @param int $id
     * @return void
     */
    private static function deleteVolumeMetadataFiles(int $id): void
    {
        if ($id <= 0) {
            throw new InvalidArgumentException("Invalid volume ID: must be positive integer");
        }

        // Build and normalize base path
        $baseDir = rtrim(REVIEW_PUBLIC_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'volumes';
        $path = $baseDir . DIRECTORY_SEPARATOR . $id;

        $realBase = realpath($baseDir);
        $realTarget = realpath($path);

        // If the target doesn't exist, nothing to do
        if ($realTarget === false) {
            return;
        }

        // Ensure the target is inside the base directory
        if (!str_starts_with($realTarget, $realBase)) {
            throw new RuntimeException("Deletion path is outside the allowed directory");
        }

        // Use child-first order to delete files before directories
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($realTarget, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $file) {
            $filePath = $file->getPathname();

            // Symlink protection
            if ($file->isLink()) {
                continue;
            }

            // File or directory deletion
            if ($file->isDir()) {
                if (!rmdir($filePath)) {
                    throw new RuntimeException("Failed to delete directory: $filePath");
                }
            } else {
                if (!unlink($filePath)) {
                    throw new RuntimeException("Failed to delete file: $filePath");
                }
            }
        }

        // Remove the main directory
        if (!rmdir($realTarget)) {
            throw new RuntimeException("Failed to delete base directory: $realTarget");
        }
    }



}
