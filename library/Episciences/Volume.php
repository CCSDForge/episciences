<?php

use Episciences\Search\Solr\JsonResponse;
use Psr\Log\LogLevel;

class Episciences_Volume
{
    public const MARKDOWN_TO_HTML = 'markdownToHtml';
    public const HTML_TO_MARKDOWN = 'htmlToMarkdown';
    const VOLUME_PAPER_POSITIONS = 'paper_positions';
    const TRANSLATION_FILE = 'volumes.php';
    const SETTING_STATUS = 'status';
    public const DEFAULT_FETCH_MODE = 'array';

    // Volume settings names
    const SETTING_CURRENT_ISSUE = 'current_issue';
    const SETTING_SPECIAL_ISSUE = 'special_issue';
    const SETTING_ACCESS_CODE = 'access_code';
    const UNLABELED_VOLUME = 'Unlabeled volume';
    const PAPER_POSITION_NEEDS_TO_BE_SAVED = 'needsToBeSaved';

    // volume proceeding (conference act)
    const VOLUME_CONFERENCE_NAME = 'conference_name';
    const VOLUME_CONFERENCE_THEME = 'conference_theme';
    const VOLUME_CONFERENCE_ACRONYM = 'conference_acronym';
    const VOLUME_CONFERENCE_NUMBER = 'conference_number';
    const VOLUME_CONFERENCE_LOCATION = 'conference_location';
    const VOLUME_CONFERENCE_START_DATE = 'conference_start';
    const VOLUME_CONFERENCE_END_DATE = 'conference_end';
    const VOLUME_CONFERENCE_DOI = 'conference_proceedings_doi';

    const VOLUME_IS_PROCEEDING = 'is_proceeding';

    const VOLUME_YEAR = 'year';

    const VOLUME_NUM = 'num';
    public const VOLUME_PREFIX_DESCRIPTION = 'description_';
    public const VOLUME_PREFIX_TITLE = 'title_';

    protected $_db = null;
    private $_vid;
    private $_rvid;
    private $_position;
    private $_settings = [];
    private array $_metadatas = [];
    private $_indexedPapers = null;
    private $_paperPositions = [];
    /** @var array<int, Episciences_Reviewer>|null */
    private $_reviewers;
    private $_editors;
    private ?bool $_editorsActiveState = null;
    // Copy Editors
    /** @var array<int, Episciences_CopyEditor>|null null until loaded */
    private ?array $_copyEditors = null;
    private ?bool $_copyEditorsActiveState = null;
    private $_bib_reference = null;

    private ?string $_vol_type = null;
    private ?string $_vol_year = null;
    private $_vol_num = null;
    private int $nbOfPapersInVolume = 0;
    private ?array $titles = null;
    private ?array $descriptions = null;

    /**
     * Episciences_Volume constructor.
     * @param array|null $options
     */
    public function __construct(array $options = null)
    {
        $this->_db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (is_array($options)) {
            $this->setOptions($options);
        }
    }

    /**
     * @param array $options
     * @return $this
     */
    public function setOptions(array $options): self
    {
        $methods = get_class_methods($this);
        foreach ($options as $key => $value) {
            $key = strtolower($key);
            $method = 'set' . ucfirst($key);
            if (in_array($method, $methods, true)) {
                $this->$method($value);
            }
        }
        if (!$this->getSetting(self::SETTING_ACCESS_CODE)) {
            $this->createAccessCode();
        }

        return $this;
    }

    /**
     * @param $setting
     * @return bool|mixed
     */
    public function getSetting($setting)
    {
        $settings = $this->getSettings();

        if (array_key_exists($setting, $settings)) {
            return $settings[$setting];
        }

        return false;
    }

    /**
     * @return array
     */
    public function getSettings(): array
    {
        return $this->_settings;
    }

    /**
     * @param $settings
     * @return $this
     */
    public function setSettings($settings): self
    {
        $this->_settings = $settings;
        return $this;
    }

    /**
     * @return string
     */
    private function createAccessCode(): string
    {
        $code = uniqid('', false);
        $this->setSetting('access_code', $code);
        return $code;
    }

    /**
     * @param $setting
     * @param $value
     * @return $this
     */
    public function setSetting($setting, $value): self
    {
        $this->_settings[$setting] = (string)$value;
        return $this;
    }

    /**
     * Find gaps in the ordering of papers in volumes eg [3,[X],5,6,7]
     * @param array $sorted_papers a sorted array of papers
     * @return array array of gaps
     */
    public static function findGapsInPaperOrders(array $sorted_papers): array
    {
        $gaps = [];
        $actualArray = array_keys($sorted_papers);

        if(empty($actualArray)){
            return $gaps;
        }

        for ($index = 0; $index < max($actualArray); $index++) {
            if (!in_array($index, $actualArray, true)) {
                $gaps[] = $index;
            }
        }
        return $gaps;
    }

    /**
     * @param array $volOrSectArray
     * @param string $type
     * @return array
     * @throws Zend_Exception
     */
    public static function volumesOrSectionsToPublicArray(array $volOrSectArray, string $type): array
    {
        $arrayOfVolOrSect = [];
        $paperArray = [];
        $formatAsArrayMappings['docid'] = 'docid';
        $formatAsArrayMappings['paperid'] = 'paperid';
        $formatAsArrayMappings['url'] = 'es_doc_url_s';
        $formatAsArrayMappings['identifier'] = 'identifier_s';
        $formatAsArrayMappings['version'] = 'version_td';


        if ($type === Episciences_Volume::class) {
            /**
             * @var $volOrSectObj Episciences_Volume
             */
            $getId = 'getVid';
            $status = Episciences_Volume::SETTING_STATUS;

        } elseif ($type === Episciences_Section::class) {
            /**
             * @var $volOrSectObj Episciences_Section
             */
            $getId = 'getSid';
            $status = Episciences_Section::SETTING_STATUS;
        } else {
            trigger_error(sprintf('Unexpected type %s at %s', $type, __FUNCTION__), E_USER_WARNING);
            return [];
        }

        foreach ($volOrSectArray as $kVolOrSect => $volOrSectObj) {

            try {
                $volOrSectObj->loadIndexedPapers();
            } catch (Exception $exception) {
                $arrayOfVolOrSect[$kVolOrSect]['papers'] = $paperArray;
                continue;
            }

            $arrayOfVolOrSect[$kVolOrSect]['id'] = $volOrSectObj->$getId();
            $arrayOfVolOrSect[$kVolOrSect]['position'] = $volOrSectObj->getPosition();
            $arrayOfVolOrSect[$kVolOrSect]['name'] = $volOrSectObj->getName();
            $arrayOfVolOrSect[$kVolOrSect][$status] = $volOrSectObj->getStatus();
            foreach ($volOrSectObj->getIndexedPapers() as $kPaper => $paper) {
                foreach ($formatAsArrayMappings as $volKeyName => $volValue) {
                    if (isset($paper[$volValue])) {
                        $paperArray[$kPaper][$volKeyName] = $paper[$volValue];
                    }
                }
            }
            $arrayOfVolOrSect[$kVolOrSect]['papers'] = $paperArray;
        }
        return $arrayOfVolOrSect;
    }

    /**
     * Returns editors assigned to the volume
     */
    public function getEditors(bool $active = true): array
    {
        if (!isset($this->_editors) || $this->_editorsActiveState !== $active) {
            $this->loadEditors($active);
        }
        return $this->_editors;
    }

    /**
     * Active editors of the volume who may be assigned to a paper: only the valid accounts, like the editors of the
     * journal. getEditors() keeps the other accounts: they are still editors of the volume (pages, exports).
     * @return array<int, Episciences_Editor>
     */
    public function getAssignableEditors(): array
    {
        return array_filter(
            $this->getEditors(),
            static fn(Episciences_Editor $editor): bool => $editor->getIs_valid() === Episciences_UsersManager::VALID_USER
        );
    }

    /**
     * Assigne des rédacteurs au volume
     * @param $editors
     * @return $this
     */
    public function setEditors($editors): static
    {
        $this->_editors = $editors;
        return $this;
    }

    public function markEditorsLoaded(bool $active = true): void
    {
        $this->_editorsActiveState = $active;
    }

    public function loadEditors(bool $active = true): void
    {
        $select = $this->loadVolumeAssignmentsForRoleQuery(Episciences_User_Assignment::ROLE_EDITOR);

        $result = $this->_db->fetchAssoc($select);
        $editors = [];

        if ($active && !empty($result)) {
            $result = array_filter($result, function ($user) {
                return ($user['STATUS']) == Episciences_User_Assignment::STATUS_ACTIVE;
            });
        }

        if ($result) {

            foreach ($result as $uid => $user) {
                $editor = new Episciences_Editor();
                try {
                    // Local USER table only, like Episciences_VolumesManager::loadEditorsForVolumes()
                    $editor->find($uid);
                } catch (Zend_Db_Statement_Exception $e) {
                    trigger_error($e->getMessage(), E_USER_WARNING);
                    continue;
                }
                $editor->setWhen($user['WHEN']);
                $editor->setStatus($user['STATUS']);
                $editors[$uid] = $editor;
            }
        }

        $this->setEditors($editors);
        $this->_editorsActiveState = $active;

    }

    /**
     *
     * @param string $role
     * @return Zend_Db_Select
     */
    private function loadVolumeAssignmentsForRoleQuery(string $role)
    {

        $roles = ($role === Episciences_User_Assignment::ROLE_EDITOR) ?
            [Episciences_Acl::ROLE_GUEST_EDITOR, Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_CHIEF_EDITOR] :
            (array)$role;

        // the latest assignment of each user (highest ID: two assignments can have the same date)
        $subquery = $this->_db->select()
            ->from(T_ASSIGNMENTS, ['LAST_ID' => new Zend_Db_Expr('MAX(ID)')])
            ->where('ITEM = ?', Episciences_User_Assignment::ITEM_VOLUME)
            ->where('ITEMID = ?', $this->getVid())
            ->where('ROLEID = ?', $role)
            ->group('UID');

        return $this->_db->select()
            ->from(['a' => T_ASSIGNMENTS], ['UID', 'STATUS', 'WHEN'])
            ->joinUsing(T_USERS, 'UID', ['LANGUEID', 'SCREEN_NAME'])
            ->join(['b' => $subquery], 'a.ID = b.LAST_ID', [])
            ->join(['ur' => T_USER_ROLES], 'ur.UID = a.UID')
            ->where('ur.ROLEID IN (?)', $roles)
            ->where('ur.RVID = ?', $this->getRvid() ?: (defined('RVID') ? RVID : 0));
    }

    /**
     * @return mixed
     */
    public function getVid()
    {
        return $this->_vid;
    }

    /**
     * @param $vid
     * @return $this
     */
    public function setVid($vid)
    {
        $this->_vid = (int)$vid;
        return $this;
    }

    /**
     * @return mixed
     */
    public function getReviewers()
    {
        if (!isset($this->_reviewers)) {
            $this->loadReviewers();
        }
        return $this->_reviewers;
    }

    /**
     *
     */
    public function loadReviewers(): void
    {
        $sql = $this->_db->select()
            ->from(T_REVIEWER_POOL, ['UID'])
            ->where('RVID = ?', RVID)
            ->where('VID = ?', $this->getVid());

        $uids = $this->_db->fetchCol($sql);
        $reviewers = [];
        foreach ($uids as $uid) {
            $oReviewer = new Episciences_Reviewer;
            if ($oReviewer->findWithCAS($uid)) {
                $reviewers[$uid] = $oReviewer;
            }
        }

        $this->setReviewers($reviewers);
    }

    /**
     * @param $reviewers
     * @return $this
     */
    public function setReviewers($reviewers)
    {
        $this->_reviewers = $reviewers;
        return $this;
    }

    /**
     * Assigne des rédacteurs au volume
     * @param $ids
     * @param array $params
     * @return array|bool
     */
    public function assign($ids, array $params = [])
    {
        $params = [
            'rvid' => Ccsd_Tools::ifsetor($params['rvid'], RVID),
            'itemid' => $this->getVid(),
            'item' => Episciences_User_Assignment::ITEM_VOLUME,
            'roleid' => Episciences_User_Assignment::ROLE_EDITOR,
            'status' => Ccsd_Tools::ifsetor($params['status'], Episciences_User_Assignment::STATUS_ACTIVE)
        ];

        return Episciences_UsersManager::assign($ids, $params);
    }

    /**
     * Désassigne des rédacteurs du volume
     * @param $ids
     * @param array $params
     * @return array|bool
     */
    public function unassign($ids, array $params = [])
    {
        $params = [
            'rvid' => Ccsd_Tools::ifsetor($params['rvid'], RVID),
            'itemid' => $this->getVid(),
            'item' => Episciences_User_Assignment::ITEM_VOLUME,
            'roleid' => Episciences_User_Assignment::ROLE_EDITOR
        ];

        return Episciences_UsersManager::unassign($ids, $params);
    }

    public function getSolrCountOfVolumePapers(): int
    {

        $numFound = 0;
        $query = 'q=*%3A*';
        $query .= '&' . JsonResponse::QUERY_PARAMETERS . '&omitHeader=true';
        $query .= '&fq=revue_id_i:' . RVID;
        $query .= '&fq=(volume_id_i:' . $this->getVid() . '+OR+secondary_volume_id_i:' . $this->getVid() . ')';
        $query .= '&rows=0';

        $result = Episciences_Tools::solrCurl($query);
        $result = JsonResponse::decode($result);

        if ($result && array_key_exists('response', $result)) {
            $response = $result['response'];
            $numFound = (int)$response['numFound'];
        }

        $this->setNbOfPapersInVolume($numFound);
        return $numFound;

    }

    /**
     * @throws Exception
     */
    public function loadIndexedPapers(): void
    {
        $query = 'q=*%3A*';
        $query .= '&sort=publication_date_tdate+asc&' . JsonResponse::QUERY_PARAMETERS . '&omitHeader=true';
        $query .= '&fq=revue_id_i:' . RVID;
        $query .= '&fq=(volume_id_i:' . $this->getVid() . '+OR+secondary_volume_id_i:' . $this->getVid() . ')';
        $query .= '&rows=1000';

        $result = Episciences_Tools::solrCurl($query);
        $result = JsonResponse::decode($result);


        if ($result && array_key_exists('response', $result)) {

            $positions = $this->getPaperPositions();
            $response = $result['response'];
            $papers = $response['docs'];
            $sorted_papers = [];
            $unsorted_papers = [];

            if (!empty($positions)) {
                $positions = array_flip($positions);
                foreach ($papers as $paper) {
                    if (array_key_exists($paper['paperid'], $positions)) {
                        $sorted_papers[$positions[$paper['paperid']]] = $paper;
                    } else {
                        $unsorted_papers[] = $paper;
                    }
                }
                ksort($sorted_papers);

                // Here we must use array_merge to avoid overwriting keys and thus loosing papers
                // The arrays contain numeric keys, so the later value will not overwrite the original value, but will be appended.
                $sorted_papers = array_merge($sorted_papers, $unsorted_papers);
            } else {
                $sorted_papers = $papers;
            }

            $this->setIndexedPapers($sorted_papers);
        }
    }

    /**
     * @return array
     */
    public function getPaperPositions(): array
    {
        if (empty($this->_paperPositions)) {
            $this->loadPaperPositions();
        }
        return $this->_paperPositions;
    }

    /**
     * @param $positions
     */
    public function setPaperPositions($positions)
    {
        $this->_paperPositions = $positions;
    }

    /**
     *
     */
    public function loadPaperPositions(): void
    {
        $positions = [];
        try {
            $select = $this->_db->select()
                ->from(T_VOLUME_PAPER_POSITION, ['POSITION', 'PAPERID'])
                ->where('VID = ?', $this->getVid())
                ->order('POSITION');

            $tmp = $this->_db->fetchPairs($select);
            reset($tmp); // Remet le pointeur interne de tableau au début
            if (key($tmp) === 1) {
                foreach ($tmp as $position => $paperId) {
                    $i = $position - 1;
                    $positions[$i] = $paperId;
                }
            } else {
                $positions = $tmp;
            }
        } catch (Exception $exception) {
            Episciences_View_Helper_Log::log($exception->getMessage(), LogLevel::CRITICAL);
        }

        $this->setPaperPositions($positions);
    }

    /**
     * @return null
     */
    public function getIndexedPapers()
    {
        return $this->_indexedPapers;
    }

    /**
     * @param $indexedPapers
     */
    public function setIndexedPapers($indexedPapers)
    {
        $this->_indexedPapers = $indexedPapers;
    }

    /**
     *
     */
    public function loadSettings()
    {
        $select = $this->_db->select()
            ->from(T_VOLUME_SETTINGS, ['SETTING', 'VALUE'])
            ->where('VID = ?', $this->getVid());

        $this->setSettings($this->_db->fetchPairs($select));
    }


    public function loadMetadatas(): void
    {
        $allMetadata = [];

        $select = $this->_db->select()
            ->from(T_VOLUME_METADATAS)
            ->where('VID = ?', $this->getVid())
            ->order('POSITION');
        $result = $this->_db->fetchAssoc($select);

        foreach ($result as $data) {
            $values = [
                'ID' => $data['ID'],
                'title' => $data['titles'],
                'content' => $data['CONTENT'],
                'VID' => $data['VID'],
                'FILE' => $data['FILE'],
                'date_creation' => $data['date_creation'],
                'date_updated' => $data['date_updated']
            ];

            Episciences_VolumesAndSectionsManager::dataProcess($values, 'decode', ['title', 'content']);

            $metadata = new Episciences_Volume_Metadata($values);
            $allMetadata[$metadata->getId()] = $metadata;
        }

        $this->setMetadatas($allMetadata);
    }

    /**
     * @param $id
     * @return bool|mixed
     */
    public function getMetadata($id)
    {
        if (array_key_exists($id, $this->getMetadatas())) {
            return $this->_metadatas[$id];
        }
        return false;
    }

    /**
     * @return array
     */
    public function getMetadatas(): array
    {
        return $this->_metadatas;
    }

    public function getCover(): ?Episciences_Volume_Metadata
    {
        foreach ($this->_metadatas as $metadata) {
            if ($metadata->isCover()) {
                return $metadata;
            }
        }
        return null;
    }

    /**
     * @param $metadatas
     */

    public function setMetadatas(array $metadatas = [])
    {
        $this->_metadatas = $metadatas;
    }

    /**
     * @return array
     */
    public function toArray(): array
    {
        $res['vid'] = $this->getVid();
        $res['rvid'] = $this->getRvid();
        $res['position'] = $this->getPosition();
        $res['bib_reference'] = $this->getBib_reference();
        $res['titles'] = $this->getTitles();
        $res['descriptions'] = $this->getDescriptions();
        $res['settings'] = $this->getSettings();
        $res['metadatas'] = $this->getMetadatas();

        return $res;
    }

    public function toPublicArray(): array
    {
        $res['vid'] = $this->getVid();
        $res['name'] = $this->getName();
        return $res;
    }


    /**
     * @return mixed
     */
    public function getRvid()
    {
        return $this->_rvid;
    }

    /**
     * @param $rvId
     * @return $this
     */
    public function setRvid($rvId): self
    {
        $this->_rvid = $rvId;
        return $this;
    }

    /**
     * @return mixed
     */
    public function getPosition()
    {
        return $this->_position;
    }

    /**
     * @param $position
     * @return $this
     */
    public function setPosition($position): self
    {
        $this->_position = $position;
        return $this;
    }

    /**
     * @param array $data form data volume
     * @param int|null $vid
     * @param array $post form data volume metadata
     * @param string|null $doiPrefix journal DOI prefix the proceedings DOI was validated with, looked up otherwise
     * @param bool|null $isDoiLocked whether the proceedings DOI was already sent to Crossref, looked up otherwise
     * @return bool
     */
    public function save(array $data, ?int $vid = null, array $post = [], ?string $doiPrefix = null, ?bool $isDoiLocked = null): bool
    {
        $post = array_merge($post, $data);
        $post['title'] = Episciences_VolumesManager::revertVolumeTitleToTextArray($post) ?? null;
        $post['description'] = Episciences_VolumesManager::revertVolumeDescriptionToTextareaArray($post) ?? null;
        $post['bib_reference'] = $post['bib_reference'] ?? null;

        // Enregistrement de la position des articles
        if (
            isset($post[self::VOLUME_PAPER_POSITIONS]) && ($vid !== null)
        ) {
            $this->savePaperPositionsInVolume($vid, $post[self::VOLUME_PAPER_POSITIONS]);
        }

        $settings = [
            self::SETTING_STATUS => $data['status'] ?? 0,
            self::SETTING_CURRENT_ISSUE => $data['current_issue'] ?? 0,
            self::SETTING_SPECIAL_ISSUE => $data['special_issue'] ?? 0,
            self::SETTING_ACCESS_CODE => $this->getSetting('access_code'),
            self::VOLUME_IS_PROCEEDING => $data['is_proceeding'] ?? 0,
            self::VOLUME_CONFERENCE_NAME => $data['conference_name'] ?? '',
            self::VOLUME_CONFERENCE_THEME => $data['conference_theme'] ?? '',
            self::VOLUME_CONFERENCE_ACRONYM => $data['conference_acronym'] ?? '',
            self::VOLUME_CONFERENCE_NUMBER => $data['conference_number'] ?? '',
            self::VOLUME_CONFERENCE_LOCATION => $data['conference_location'] ?? '',
            self::VOLUME_CONFERENCE_START_DATE => $data['conference_start'] ?? '',
            self::VOLUME_CONFERENCE_END_DATE => $data['conference_end'] ?? '',
        ];

        $settingsProceeding = [
            self::VOLUME_IS_PROCEEDING => $data['is_proceeding'] ?? 0,
            self::VOLUME_CONFERENCE_NAME => $data['conference_name'] ?? '',
            self::VOLUME_CONFERENCE_THEME => $data['conference_theme'] ?? '',
            self::VOLUME_CONFERENCE_ACRONYM => $data['conference_acronym'] ?? '',
            self::VOLUME_CONFERENCE_NUMBER => $data['conference_number'] ?? '',
            self::VOLUME_CONFERENCE_LOCATION => $data['conference_location'] ?? '',
            self::VOLUME_CONFERENCE_START_DATE => $data['conference_start'] ?? '',
            self::VOLUME_CONFERENCE_END_DATE => $data['conference_end'] ?? '',
        ];

        if ((int)$settings[self::SETTING_SPECIAL_ISSUE] === 1 && !$settings['access_code']) {
            $settings[self::SETTING_ACCESS_CODE] = $this->createAccessCode();
        }


        $proceedingsDoi = $this->resolveProceedingsDoi($post, $vid, $doiPrefix, $isDoiLocked);
        $settings[self::VOLUME_CONFERENCE_DOI] = $proceedingsDoi;
        $settingsProceeding[self::VOLUME_CONFERENCE_DOI] = $proceedingsDoi;
        $this->setSetting(self::VOLUME_IS_PROCEEDING, $settings[self::VOLUME_IS_PROCEEDING]);
        $this->setSetting(self::VOLUME_CONFERENCE_DOI, $proceedingsDoi);

        $this->setVol_year(!empty($post['year']) ? $post['year'] : null);
        $this->setVol_num($post['num'] ?? null);
        $this->setBib_reference($post['bib_reference']);

        if ($data['special_issue'] === "1" && $data['is_proceeding'] === "1") {
            $this->setVol_type('special_issue,proceedings');
        } elseif ($data['special_issue'] === "1") {
            $this->setVol_type('special_issue');
        } elseif (isset($data['is_proceeding']) && $data['is_proceeding'] === "1") {
            $this->setVol_type('proceedings');
        } else {
            $this->setVol_type(null);
        }
        $this->setTitles($post['title']);
        $this->setDescriptions($post['description']);

        // Ajout d'un nouveau volume
        if (!$vid) {
            // Récupération de la position du volume
            //$position = $this->getNewVolumePosition();

            // Enregistrement du volume
            $vid = $this->addNewVolume();

            if ($vid === 0) {
                return false;
            }

            $this->setVid($vid);

            // Enregistrement des paramètres du volume
            $this->saveVolumeArraySettings($settings, $vid);
            if (isset($data['is_proceeding']) && $data['is_proceeding'] === '1') {
                $volumeProceeding = new Episciences_VolumeProceeding();
                $volumeProceeding->saveVolumeArrayProceeding($settingsProceeding, $vid);
            }

            // Enqueue Next.js cache revalidation for new volume
            $rvcode = defined('RVCODE') ? RVCODE : null;
            if ($rvcode !== null) {
                \Episciences\Next\RevalidationService::enqueueTag($rvcode, "volumes-{$rvcode}");
            }

        } else {
            // Modification d'un volume
            $this->updateVolume();

            // Mise à jour des paramètres du volume
            $this->saveVolumeArraySettings($settings, $vid, true);

            if ($data['is_proceeding'] === '1') {
                $volumeProceeding = new Episciences_VolumeProceeding();
                $volumeProceeding->saveVolumeArrayProceeding($settingsProceeding, $vid, true);
            }

            // Enqueue Next.js cache revalidation for updated volume
            $rvcode = defined('RVCODE') ? RVCODE : null;
            if ($rvcode !== null) {
                \Episciences\Next\RevalidationService::enqueueTags($rvcode, [
                    "volume-{$vid}",
                    "volumes-{$rvcode}",
                ]);
            }

        }

        return true;
    }


    /**
     * DOI of the proceedings to store. Once requested or registered it is kept whatever is posted
     * (the suffix input is read-only then, and the stored status is the only one trusted);
     * before that it follows the posted suffix, empty when the volume is not a proceedings,
     * when there is no suffix or no journal DOI prefix.
     *
     * @param array<string, mixed> $post
     */
    private function resolveProceedingsDoi(array $post, ?int $vid, ?string $doiPrefix, ?bool $isDoiLocked): string
    {
        $isDoiLocked ??= $vid && \Episciences\Volume\DoiQueueManager::isDoiLocked($vid);

        if ($isDoiLocked) {
            return (string)$this->getSetting(self::VOLUME_CONFERENCE_DOI);
        }

        // Not checked by ProceedingsValidator unless the volume is a proceedings
        if ((string)($post[self::VOLUME_IS_PROCEEDING] ?? '') !== '1') {
            return '';
        }

        $suffix = trim((string)($post[self::VOLUME_CONFERENCE_DOI] ?? ''));
        $doiPrefix ??= Episciences_VolumesManager::getJournalDoiPrefix();

        if ($suffix === '' || $doiPrefix === '') {
            return '';
        }

        return \Episciences\Volume\ProceedingsValidator::buildDoi($doiPrefix, RVCODE, $suffix);
    }

    /**
     * Save Paper positions from a form (with jquery sortable) in a Volume
     * @param $vid
     * @param $paper_positions
     */
    public function savePaperPositionsInVolume($vid, $paper_positions): void
    {
        // value="paper-126,paper-38"
        $positionsFromFormular = explode(',', $paper_positions);
        $paper_positions = [];
        foreach ($positionsFromFormular as $position => $paper) {
            $paperid = substr($paper, 6); // paper-126
            if (!is_numeric($paperid) || !is_numeric($position)) {
                continue;
            }
            $paper_positions[(int)$position] = (int)$paperid;
        }

        if (!empty($paper_positions)) {
            Episciences_VolumesManager::savePaperPositionsInVolume($vid, $paper_positions);
        }
    }

    /**
     * @return int
     */
    private function getNewVolumePosition(): int
    {
        $select = $this->_db->select()->from(T_VOLUMES, new Zend_Db_Expr('MAX(POSITION)+1'))->where('RVID = ?', RVID);
        $position = $this->_db->fetchOne($select);
        if (empty($position)) {
            $position = 1;
        }
        return (int)$position;
    }

    /**
     * Get processed volume data for saving.
     *
     * @return array
     */
    private function getVolumeDataForSave(): array
    {
        $data = [
            'BIB_REFERENCE' => $this->getBib_reference(),
            'titles' => $this->preProcess($this->getTitles()),
            'descriptions' => $this->preProcess($this->getDescriptions()),
            'vol_type' => $this->getVol_type(),
            'vol_year' => $this->getVol_year(),
            'vol_num' => $this->getVol_num(),
        ];

        Episciences_VolumesAndSectionsManager::dataProcess($data);

        return $data;
    }

    /**
     * Add a new volume, return a New volume VID
     * @return int the New volume id OR 0 if we fail
     */
    private function addNewVolume(): int
    {
        if (!$this->getRvid()) { // If RVID has not been defined, it is specified here
            $this->setRvid(RVID);
        }

        $values = $this->getVolumeDataForSave();
        $values['RVID'] = $this->getRvid();
        $values['POSITION'] = 0;

        try {
            $affectedRows = $this->_db->insert(T_VOLUMES, $values);
        } catch (Zend_Db_Adapter_Exception $exception) {
            return 0;
        }

        if ($affectedRows != 1) {
            $vid = 0;
        } else {
            $vid = $this->_db->lastInsertId();
            $result = Episciences_VolumesAndSectionsManager::sort();
        }

        return $vid;

    }

    /**
     * @param array $settings
     * @param int $vid
     * @param bool $update
     */
    private function saveVolumeArraySettings(array $settings, int $vid, bool $update = false)
    {
        foreach ($settings as $setting => $value) {
            $this->saveVolumeSetting($setting, $value, $vid, $update);
        }
    }

    /**
     * @param $setting
     * @param $value
     * @param int $vid
     * @param bool $update
     */
    private function saveVolumeSetting($setting, $value, int $vid, bool $update = false)
    {
        try {

            if (!$update) {
                $this->_db->insert(T_VOLUME_SETTINGS, ['SETTING' => $setting, 'VALUE' => $value, 'VID' => $vid]);
            } else {
                $sql = $this->_db->quoteInto('INSERT INTO ' . T_VOLUME_SETTINGS . ' (SETTING, VALUE, VID) VALUES (?)
                AS new_row ON DUPLICATE KEY UPDATE VALUE = new_row.VALUE', ['SETTING' => $setting, 'VALUE' => $value, 'VID' => $vid]);
                $this->_db->query($sql);
            }
        } catch (Zend_Db_Adapter_Exception $exception) {
            trigger_error($exception->getMessage(), E_USER_WARNING);
        }
    }

    /**
     * Save volume metadata from POST data with XSS prevention
     * @param array $post POST data containing metadata
     * @return bool Success status
     * @throws JsonException
     */
    public function saveVolumeMetadata($post): bool
    {
        if (empty($post) || !is_array($post)) {
            return false;
        }

        $position = 0;
        $newMetadataIds = [];
        $errors = [];

        foreach ($post as $key => $value) {
            if (!str_starts_with($key, 'md_ui-id-')) {
                continue;
            }

            $position++;

            try {
                $decodedValues = $this->decodeAndValidateMetadata($value);
            } catch (JsonException $e) {
                $errors[] = "Failed to decode metadata for key {$key}: " . $e->getMessage();
                continue;
            }

            // Sanitize user input to prevent XSS
            $sanitizedValues = $this->sanitizeMetadataValues($decodedValues);

            $sanitizedValues = $this->discardForeignMetadataId($sanitizedValues);

            // Add required fields
            $sanitizedValues['vid'] = $this->getVid();
            $sanitizedValues['position'] = $position;

            $metadata = new Episciences_Volume_Metadata($sanitizedValues);

            if (!$metadata->save()) {
                $errors[] = "Failed to save metadata at position {$position}";
                continue;
            }

            $this->setMetadata($metadata);
            $newMetadataIds[] = $metadata->getId();
        }

        // Handle volume cover separately
        $existingCover = $this->getCover();

        if (!empty($post['cover_data'])) {
            try {
                $coverData = json_decode($post['cover_data'], true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                $errors[] = 'Failed to decode cover_data: ' . $e->getMessage();
                $coverData = [];
            }
            $coverAction = $coverData['action'] ?? '';

            if ($coverAction === 'delete') {
                // Intentionally excluded from $newMetadataIds → deleteOldMetadata() removes it
            } elseif ($coverAction === 'save' && !empty($coverData['tmpfile'])) {
                try {
                    $tmpfile = json_decode($coverData['tmpfile'], true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException $e) {
                    $errors[] = 'Failed to decode cover tmpfile: ' . $e->getMessage();
                    $tmpfile = null;
                }

                if ($tmpfile !== null) {
                    $langs = array_keys(Episciences_Tools::getLanguages());
                    $coverTitles = array_fill_keys($langs, Episciences_Volume_Metadata::COVER_TITLE_KEY);

                    $coverMetadata = new Episciences_Volume_Metadata([
                        'id'       => $existingCover?->getId(),
                        'vid'      => $this->getVid(),
                        'title'    => $coverTitles,
                        'content'  => [],
                        'file'     => $existingCover?->getFile(),
                        'tmpfile'  => $tmpfile,
                        'position' => 0,
                    ]);

                    if ($coverMetadata->save()) {
                        $this->setMetadata($coverMetadata);
                        $newMetadataIds[] = $coverMetadata->getId();
                    } else {
                        $errors[] = 'Failed to save cover metadata';
                    }
                }
            }
        } elseif ($existingCover) {
            // No cover action posted → preserve existing cover
            $newMetadataIds[] = $existingCover->getId();
        }

        // Clean up old metadata
        $this->deleteOldMetadata($newMetadataIds);

        // Log errors if any occurred
        if (!empty($errors)) {
            error_log('Volume metadata save errors: ' . implode('; ', $errors));
        }

        return empty($errors);
    }

    /**
     * Decode and validate JSON metadata from form input
     * @param string $value JSON string from form
     * @return array Decoded metadata
     * @throws JsonException
     */
    private function decodeAndValidateMetadata(string $value): array
    {
        $decodedValues = json_decode($value, true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($decodedValues)) {
            throw new JsonException('Decoded metadata must be an array');
        }

        // Handle nested tmpfile JSON
        if (array_key_exists('tmpfile', $decodedValues) && !empty($decodedValues['tmpfile'])) {
            $decodedValues['tmpfile'] = json_decode(
                $decodedValues['tmpfile'],
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        }

        return $decodedValues;
    }

    /**
     * Sanitize metadata values to prevent XSS attacks
     * @param array $values Raw metadata values
     * @return array Sanitized metadata values
     */
    private function sanitizeMetadataValues(array $values): array
    {
        $sanitized = [];

        // Sanitize title array - HTML escape each language version
        if (isset($values['title']) && is_array($values['title'])) {
            $sanitized['title'] = [];
            foreach ($values['title'] as $lang => $title) {
                if (is_string($title)) {
                    $sanitized['title'][$lang] = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
                }
            }
        }

        // Sanitize content array - HTML escape each language version
        if (isset($values['content']) && is_array($values['content'])) {
            $sanitized['content'] = [];
            foreach ($values['content'] as $lang => $content) {
                if (is_string($content)) {
                    $sanitized['content'][$lang] = htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
                }
            }
        }

        // Pass through safe values without modification
        $safeFields = ['id', 'tmpfile', 'file', 'deletelist'];
        foreach ($safeFields as $field) {
            if (isset($values[$field])) {
                $sanitized[$field] = $values[$field];
            }
        }

        return $sanitized;
    }

    /**
     * A client-supplied metadata id is only honoured for a row that already belongs to this volume;
     * otherwise it is dropped so that a new row is created instead of overwriting another one.
     * The id is normalised to an integer: a float such as 7.5 would match key 7 here but no row in the UPDATE,
     * and the cleanup of old metadata would then delete row 7.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function discardForeignMetadataId(array $values): array
    {
        $id = isset($values['id']) ? filter_var($values['id'], FILTER_VALIDATE_INT) : false;

        if ($id === false || !array_key_exists($id, $this->getMetadatas())) {
            unset($values['id']);
        } else {
            $values['id'] = $id;
        }

        return $values;
    }

    /**
     * @param array $newMetadataIds
     * @return void
     */
    private function deleteOldMetadata(array $newMetadataIds = []): void
    {

        foreach ($this->getMetadatas() as $oldMetadataIds => $metadata) {
            if (!in_array($oldMetadataIds, $newMetadataIds, false)) {
                $this->_db->delete(T_VOLUME_METADATAS, 'ID = ' . (int)$oldMetadataIds);
                // Metadata files live under REVIEW_PUBLIC_PATH (see Metadata::save()); using
                // REVIEW_FILES_PATH here never matched and left orphaned files on disk.
                $metadataFilePath = REVIEW_PUBLIC_PATH . 'volumes/' . $this->getVid() . '/' . $metadata->getFile();
                if ($metadata->hasFile() && file_exists($metadataFilePath)) {
                    unlink($metadataFilePath);
                }
            }
        }

    }

    /**
     * @param Episciences_Volume_Metadata $metadata
     */
    public function setMetadata(Episciences_Volume_Metadata $metadata)
    {
        $this->_metadatas[$metadata->getId()] = $metadata;
    }

    /**
     * @param string|null $lang
     * @param bool $forceResult
     * @return string
     */
    public function getName(string $lang = null, bool $forceResult = true): string
    {

        $titles = $this->getTitles();

        if (!$titles) {
            return self::UNLABELED_VOLUME;
        }

        if (null === $lang) {
            try {
                $lang = Zend_Registry::get('lang');
            } catch (Zend_Exception $e) {
                trigger_error($e->getMessage());
            }
        }

        return $forceResult ? ($titles[$lang] ?? $titles[array_key_first($titles)]) : self::UNLABELED_VOLUME;

    }

    /**
     * @param string|null $lang
     * @param bool $force
     * @return string
     */
    public function getNameKey(string $lang = null, bool $force = true): string
    {
        $titles = $this->getTitles();

        if (!empty($titles)) {

            $locale = !$lang ? Episciences_Tools::getLocale() : $lang;

            if ($locale && isset($titles[$locale])) {
                return $titles[$locale];
            }

        }

        return $force ? 'volume_' . $this->getVid() . '_title' : '';

    }

    /**
     * @return string
     */
    public function getDescriptionKey(bool $force = false): string
    {
        $descriptions = $this->getDescriptions();

        if (!empty($descriptions)) {

            $locale = Episciences_Tools::getLocale();
            if ($locale && isset($descriptions[$locale])) {
                return $descriptions[$locale];
            }
        }

        return $force ? 'volume_' . $this->getVid() . '_description' : '';
    }

    /**
     * Renvoie les préparateurs de copie assignés au volume
     * @return array<int, Episciences_CopyEditor>
     */
    public function getCopyEditors(bool $active = true): array
    {
        if (!isset($this->_copyEditors) || $this->_copyEditorsActiveState !== $active) {
            $this->loadCopyEditors($active);
        }
        return $this->_copyEditors ?? [];
    }

    /**
     * Assigne des préparateurs de copie au volume
     * @param array $copyEditors
     * @return $this
     */
    public function setCopyEditors(array $copyEditors)
    {
        $this->_copyEditors = $copyEditors;
        return $this;
    }

    /**
     * Load the copy editors assigned to the volume; like the copy editors of the journal, only the valid accounts
     */
    public function loadCopyEditors(bool $active = true): void
    {
        $select = $this->loadVolumeAssignmentsForRoleQuery(Episciences_User_Assignment::ROLE_COPY_EDITOR)
            ->where('IS_VALID = ?', Episciences_UsersManager::VALID_USER);
        $result = $this->_db->fetchAssoc($select);

        $copyEditors = [];

        if ($active && !empty($result)) {
            $result = array_filter($result, function ($user) {
                return ($user['STATUS']) == Episciences_User_Assignment::STATUS_ACTIVE;
            });
        }

        if ($result) {

            foreach ($result as $uid => $user) {
                $ce = new Episciences_CopyEditor();
                try {
                    $ce->findWithCAS($uid);
                } catch (Zend_Db_Statement_Exception $e) {
                    trigger_error($e->getMessage(), E_USER_WARNING);
                    continue;
                }
                $ce->setWhen($user['WHEN']);
                $ce->setStatus($user['STATUS']);
                $copyEditors[$uid] = $ce;
            }
        }

        $this->setCopyEditors($copyEditors);
        $this->_copyEditorsActiveState = $active;
    }

    /**
     * Keep existing positions from VOLUME_PAPER_POSITION when they exist.
     * Assign new positions (incrementing $maxPosition) when a paper has no stored position.
     * Returns a list of sorted papers for the current volume
     * @param string $fetchMode
     * @return array
     * @throws Zend_Db_Select_Exception
     * @throws Zend_Exception
     */
    public function getSortedPapersFromVolume(string $fetchMode = self::DEFAULT_FETCH_MODE): array
    {
        $paperList = [];
        $sorted_papers = [];

        $locale = Episciences_Tools::getLocale() ?: Episciences_Review::getDefaultLanguage();

        $papers = $this->getPaperListFromVolume([Episciences_Paper::STATUS_OBSOLETE]);

        $positions = $this->getPaperPositions();

        $isDefaultFetch = $fetchMode === self::DEFAULT_FETCH_MODE;

        if ($isDefaultFetch) {

            /* @var $p Episciences_paper */
            foreach ($papers as $p) {
                $docId = $p->getDocid();
                $titles = $p->getAllTitles();
                $vid = $p->getVid(); // primary volume

                if (array_key_exists($locale, $titles)) {
                    $pTitle = $titles[$locale];
                } elseif (array_key_exists(Episciences_Review::DEFAULT_LANG, $titles)) {
                    $pTitle = $titles[Episciences_Review::DEFAULT_LANG];
                } else {
                    $pTitle = $titles[array_key_first($titles)];
                }

                $paperList[$docId]['title'] = $pTitle;
                $paperList[$docId]['docid'] = $docId;
                $paperList[$docId]['vid'] = $vid;
                // RT#129760
                $paperList[$docId]['paperid'] = $p->getPaperid();
                $paperList[$docId]['status'] = $p->getStatus();
                $paperList[$docId]['identifier'] = $p->getIdentifier();
                $paperList[$docId]['version'] = $p->getVersion();
            }


        } else {
            $paperList = $papers;
        }


        if (!empty($positions)) {
            /** @var array $positions [paperId, position] */
            $positions = array_flip($positions);
            $maxPosition = max($positions);

            /**
             * @var  $docId
             * @var  array | object $paper
             */
            foreach ($paperList as $docId => $paper) {

                /** @var Episciences_Paper $currentOPaper */
                $currentOPaper = $papers[$docId];
                $paperId = $currentOPaper->getPaperid();

                if ($isDefaultFetch) {
                    $paper[self::PAPER_POSITION_NEEDS_TO_BE_SAVED] = false;
                }


                if (array_key_exists($currentOPaper->getPaperId(), $positions)) {
                    $sorted_papers[$positions[$paperId]] = $paper;
                } else {
                    $maxPosition++;
                    $paperPosition = $maxPosition;

                    if ($isDefaultFetch) {
                        $paper[self::PAPER_POSITION_NEEDS_TO_BE_SAVED] = true;

                    }

                    $sorted_papers[$paperPosition] = $paper;

                }
            }
            ksort($sorted_papers);
        } else {
            /*
             *  When the whole volume (legacy or import) has never been sorted
             *  Automagically sort
             */

            ksort($paperList);
            foreach ($paperList as $paper) {

                if ($isDefaultFetch) {
                    $paper[self::PAPER_POSITION_NEEDS_TO_BE_SAVED] = true;
                }

                $sorted_papers[] = $paper;
            }
        }

        return $sorted_papers;
    }

    /**
     * @param array $excludedStatus
     * @param bool $includeSecondaryVolume
     * @return array
     * @throws Zend_Db_Select_Exception
     * @throws Zend_Db_Statement_Exception
     */
    public function getPaperListFromVolume(array $excludedStatus = [], bool $includeSecondaryVolume = true): array
    {

        $options['is']['rvid'] = $this->getRvid();
        $options['is']['vid'] = [$this->getVid()];
        $status = empty($excludedStatus) ? Episciences_Paper::DO_NOT_SORT_THIS_KIND_OF_PAPERS : array_merge($excludedStatus, Episciences_Paper::DO_NOT_SORT_THIS_KIND_OF_PAPERS);
        $options['isNot'] = ['status' => $status];

        return Episciences_PapersManager::getList($options, $includeSecondaryVolume);

    }

    /**
     * @return null|string
     */
    public function getBib_reference()
    {
        return $this->_bib_reference;
    }

    /**
     * @param null $bibReference
     * @return Episciences_Volume
     */
    public function setBib_reference($bibReference): \Episciences_Volume
    {
        $this->_bib_reference = $bibReference;
        return $this;
    }

    public function getVol_year(): ?string
    {
        return $this->_vol_year;
    }

    public function setVol_year(string $volYear = null): \Episciences_Volume
    {
        $this->_vol_year = $volYear ?: null;
        return $this;
    }

    public function getVol_type()
    {
        return $this->_vol_type;
    }

    public function setVol_type(?string $volType): \Episciences_Volume
    {
        if (!is_null($volType)) {
            $this->_vol_type = trim(strip_tags($volType));
        } else {
            $this->_vol_type = null;
        }

        return $this;
    }

    public function getVol_num()
    {
        return $this->_vol_num;
    }

    public function setVol_num($volNum): \Episciences_Volume
    {
        if ($volNum !== null && $volNum !== '') {
            $cleaned = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', strip_tags((string)$volNum));
            $cleaned = trim($cleaned);
            $this->_vol_num = $cleaned !== '' ? $cleaned : null;
        } else {
            $this->_vol_num = null;
        }

        return $this;
    }

    /**
     * update a volume
     * @return int|null
     */
    private function updateVolume(): ?int
    {
        $where = 'VID = ' . $this->getVid();
        $data = $this->getVolumeDataForSave();

        try {
            return $this->_db->update(T_VOLUMES, $data, $where);

        } catch (Zend_Db_Adapter_Exception $exception) {
            trigger_error($exception->getMessage());
            return 0;
        }
    }

    /**
     * @param string $separator
     * @return string
     * @throws Zend_Db_Statement_Exception
     */
    public function formatEditors(string $separator = ', '): string
    {
        $screenNames = '';
        $count = 0;

        $editors = $this->getEditors();

        foreach ($editors as $editor) {
            $screenNames .= $editor->getScreenName();

            if ($count < (count($editors) - 1)) {
                $screenNames .= $separator;
            }

            ++$count;
        }

        return $screenNames;
    }

    /**
     * @return int
     */
    public function getStatus(): int
    {
        return (int)$this->getSetting(self::SETTING_STATUS);
    }

    public function isProceeding(): int
    {
        return (int)$this->getSetting(self::VOLUME_IS_PROCEEDING);
    }

    /**
     * @return array
     */
    /**
     * Conference metadata of a proceedings volume.
     *
     * Settings are expected to be loaded already: every caller reaches this method
     * through isProceeding(), which reads one of them. Load them explicitly —
     * Episciences_VolumesManager::loadSettingsForVolumes() does it for a whole list
     * in one query — rather than relying on a side effect here.
     */
    public function getProceedingInfo(): array
    {
        return [
            self::VOLUME_IS_PROCEEDING => $this->getSetting(self::VOLUME_IS_PROCEEDING),
            self::VOLUME_CONFERENCE_NAME => $this->getSetting(self::VOLUME_CONFERENCE_NAME),
            self::VOLUME_CONFERENCE_THEME => $this->getSetting(self::VOLUME_CONFERENCE_THEME),
            self::VOLUME_CONFERENCE_ACRONYM => $this->getSetting(self::VOLUME_CONFERENCE_ACRONYM),
            self::VOLUME_CONFERENCE_NUMBER => $this->getSetting(self::VOLUME_CONFERENCE_NUMBER),
            self::VOLUME_CONFERENCE_LOCATION => $this->getSetting(self::VOLUME_CONFERENCE_LOCATION),
            self::VOLUME_CONFERENCE_START_DATE => $this->getSetting(self::VOLUME_CONFERENCE_START_DATE),
            self::VOLUME_CONFERENCE_END_DATE => $this->getSetting(self::VOLUME_CONFERENCE_END_DATE),
            self::VOLUME_CONFERENCE_DOI => $this->getSetting(self::VOLUME_CONFERENCE_DOI),
        ];
    }

    /**
     * @return array|null
     */
    public function getTitles(): ?array
    {
        return $this->titles;
    }

    public function getNbOfPapersInVolume(): int
    {
        return $this->nbOfPapersInVolume;
    }

    public function setNbOfPapersInVolume(int $nbOfPapersInVolume): void
    {
        $this->nbOfPapersInVolume = $nbOfPapersInVolume;
    }

    /**
     * @param array|null $titles
     * @return Episciences_Volume
     */
    public function setTitles(?array $titles): self
    {
        $this->titles = $titles;
        return $this;
    }

    /**
     * @return array|null
     */
    public function getDescriptions(): ?array
    {
        return $this->descriptions;
    }

    /**
     * @param array|null $descriptions
     * @return Episciences_Volume
     */
    public function setDescriptions(?array $descriptions): self
    {
        $this->descriptions = $descriptions;
        return $this;
    }

    /**
     * @param array|null $assoc
     * @param string $type
     * @return array|null
     */
    public function preProcess(?array $assoc, string $type = self::HTML_TO_MARKDOWN): ?array
    {

        // todo Edition d'un volume : voir pourquoi les balises <p></p> sont ajoutées automatiquement.

//        if (!empty($assoc)) {
//
//            foreach ($assoc as $lang => $val) {
//
//                if ($type === self::MARKDOWN_TO_HTML) {
//                    $assoc[$lang] = Episciences_Tools::convertMarkdownToHtml($val);
//                } elseif ($type === self::HTML_TO_MARKDOWN) {
//                    $assoc[$lang] = Episciences_Tools::convertHtmlToMarkdown($val);
//                }
//
//            }
//        }

        return $assoc;

    }

    public function getEarliestPublicationDateFromVolume()
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()
            ->from(T_PAPERS, new Zend_Db_Expr('MIN(PUBLICATION_DATE) AS FIRST_PUB_DATE'))
            ->where('VID = ?', $this->getVid())
            ->where('STATUS = ?', Episciences_Paper::STATUS_PUBLISHED);
        return $db->fetchOne($select);
    }

    /**
     * Keep the existing position from VOLUME_PAPER_POSITION when they exist.
     * Assign a new position (incrementing max position) when a paper has no stored position.
     *
     * @param int $paperId
     * @return int|null
     */

    public function getAssignedPositionByPaperId(int $paperId): ?int
    {

        try {
            $sortedPapers = $this->getSortedPapersFromVolume('object');
        } catch (Zend_Db_Select_Exception|Zend_Exception $e) {
            Episciences_View_Helper_Log::log($e->getMessage(), LogLevel::CRITICAL);
            $sortedPapers = [];
        }


        if (empty($sortedPapers)) {
            return 0;
        }

        /**
         * @var int $position
         * @var  Episciences_Paper $paper
         */

        foreach ( $sortedPapers as $position => $paper) {

            if ($paper->getPaperid() === $paperId) {
                return $position;
            }
        }

        // Not found: assign the next position after the current maximum (per the docblock),
        // instead of returning the last, already-occupied position.
        return max(array_keys($sortedPapers)) + 1;
    }


}
