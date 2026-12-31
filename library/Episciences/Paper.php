<?php

use Episciences\AppRegistry;
use Episciences\Classification\jel;
use Episciences\Classification\msc2020;
use Episciences\Paper\CoAuthoredPapers;
use Episciences\Paper\DataDescriptorManager;
use Episciences\Paper\Export;
use Episciences\Paper\Funding\FundingReference;
use Episciences\Paper\Funding\FundingReferenceFactory;
use Episciences\Paper\GraphicalAbstract\GraphicalAbstractRepository;
use Episciences\Paper\PaperConflictChecker;
use Episciences\Paper\RelationshipMapper;
use Episciences\Paper\Spdx\LicenseCode;
use Episciences\Paper\Spdx\LicenseCodeManager;
use Episciences\Paper\Spdx\LicenseManager;
use Episciences\Paper\Spdx\LicenseSpdxResolver;
use Episciences\Paper\Spdx\NewVersionLicense;
use Episciences\Paper\TemporaryVersion\FileList;
use Episciences\QueueMessage;
use Episciences\QueueMessageManager;
use Episciences\Search\Solr\JsonResponse;
use Psr\Cache\InvalidArgumentException as InvalidArgumentExceptionAlias;
use Psr\Log\LogLevel;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Intl\Exception\MissingResourceException;
use Symfony\Component\Intl\Languages;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * Class Episciences_Paper
 */
class Episciences_Paper
{
    /**
     * Expire OAI Headers after 1 month
     */
    public const CACHE_EXPIRE_OAI_HEADER = 3600 * 24 * 31;

    /**
     * Expire metadata of UNpublished articles after 1 hour
     */
    public const CACHE_EXPIRE_METADATA_UNPUBLISHED = 3600;

    /**
     * Expire metadata of published articles after 1 month
     */
    public const CACHE_EXPIRE_METADATA_PUBLISHED = 3600 * 24 * 31;
    /** Display group (and translation key) of the linked data without relation, or with one without equivalent */
    public const LINKED_DATA_OTHER_RELATION = 'linked_data_other_relation';

    /**
     *
     */
    public const CACHE_CLASS_NAMESPACE = 'paper';
    public const JSON_DOCUMENT_COLUMN = 'DOCUMENT';
    // License problems reported to the editorial staff (see getLicenseCheckStatus())
    public const LICENSE_CHECK_MISSING = 'missing';
    public const LICENSE_CHECK_MISMATCH = 'mismatch';
    public const LICENSE_CHECK_UNRECOGNIZED = 'unrecognized';

    public const STATUS_SUBMITTED = 0;
    // reviewers have been assigned, but did not start their reports
    public const STATUS_OK_FOR_REVIEWING = 1;
    // rating has begun (at least one reviewer has starter working on his rating report)
    public const STATUS_BEING_REVIEWED = 2;
    // rating is finished (all reviewers)
    public const STATUS_REVIEWED = 3;
    public const STATUS_ACCEPTED = 4;
    public const STATUS_REFUSED = 5;
    // Stored after the identifier of a refused paper (and of its previous versions) when it is submitted again
    public const REFUSED_IDENTIFIER_SUFFIX = '-REFUSED';
    public const STATUS_OBSOLETE = 6;
    public const STATUS_WAITING_FOR_MINOR_REVISION = 7;
    public const STATUS_WAITING_FOR_COMMENTS = 8;
    public const STATUS_TMP_VERSION = 9;
    public const STATUS_NO_REVISION = 10;
    public const STATUS_NEW_VERSION = 11;
    // paper removed by contributor (before publication)
    public const STATUS_DELETED = 12;
    // paper removed by editorial board (after publication)
    public const STATUS_REMOVED = 13;
    // reviewers have been invited, but no one has accepted yet
    public const STATUS_REVIEWERS_INVITED = 14;
    public const STATUS_WAITING_FOR_MAJOR_REVISION = 15;
    public const STATUS_PUBLISHED = 16;
    // Le processus de publication peut être stoppé tant que l'article n'est pas publié
    public const STATUS_ABANDONED = 17;
    //Copy editing
    public const STATUS_CE_WAITING_FOR_AUTHOR_SOURCES = 18;
    public const STATUS_CE_AUTHOR_SOURCES_DEPOSED = 19;
    public const STATUS_CE_REVIEW_FORMATTING_DEPOSED = 20; // Copy ed.: formatting by journal completed, waiting for a final version
    public const STATUS_CE_WAITING_AUTHOR_FINAL_VERSION = 21;
    // version finale déposée en attente de validation
    public const STATUS_CE_AUTHOR_FINAL_VERSION_DEPOSED = 22;
    public const STATUS_CE_READY_TO_PUBLISH = 23;
    public const STATUS_CE_AUTHOR_FORMATTING_DEPOSED = 24; // Copy ed.: formatting by author completed, waiting for final version
    public const STATUS_TMP_VERSION_ACCEPTED = 25; // tmp version accepted
    public const STATUS_ACCEPTED_WAITING_FOR_AUTHOR_FINAL_VERSION = 26;
    public const STATUS_ACCEPTED_WAITING_FOR_MAJOR_REVISION = 27;
    public const STATUS_ACCEPTED_FINAL_VERSION_SUBMITTED_WAITING_FOR_COPY_EDITORS_FORMATTING = 28; // waiting to be edited by the Journal
    public const STATUS_TMP_VERSION_ACCEPTED_AFTER_AUTHOR_MODIFICATION = 29; // after author's modification
    public const STATUS_TMP_VERSION_ACCEPTED_WAITING_FOR_MINOR_REVISION = 30;
    public const STATUS_TMP_VERSION_ACCEPTED_WAITING_FOR_MAJOR_REVISION = 31;
    public const STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION = 32;
    public const STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION = 33; // Journal formatting approved by author

    // paper settings
    public const SETTING_UNWANTED_REVIEWER = 'unwantedReviewer';
    public const SETTING_SUGGESTED_REVIEWER = 'suggestedReviewer';
    public const SETTING_SUGGESTED_EDITOR = 'suggestedEditor';

    // paper status
    public const STATUS_CODES = [
        self::STATUS_SUBMITTED,
        self::STATUS_OK_FOR_REVIEWING,
        self::STATUS_BEING_REVIEWED,
        self::STATUS_REVIEWED,
        self::STATUS_ACCEPTED,
        self::STATUS_REFUSED,
        self::STATUS_WAITING_FOR_MINOR_REVISION,
        self::STATUS_WAITING_FOR_MAJOR_REVISION,
        self::STATUS_PUBLISHED,
        self::STATUS_ABANDONED,
        self::STATUS_CE_WAITING_FOR_AUTHOR_SOURCES,
        self::STATUS_CE_AUTHOR_SOURCES_DEPOSED,
        self::STATUS_CE_REVIEW_FORMATTING_DEPOSED,
        self::STATUS_CE_WAITING_AUTHOR_FINAL_VERSION,
        self::STATUS_CE_AUTHOR_FINAL_VERSION_DEPOSED,
        self::STATUS_CE_READY_TO_PUBLISH,
        self::STATUS_CE_AUTHOR_FORMATTING_DEPOSED,
        self::STATUS_TMP_VERSION_ACCEPTED,
        self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_FINAL_VERSION,
        self::STATUS_ACCEPTED_WAITING_FOR_MAJOR_REVISION,
        self::STATUS_TMP_VERSION_ACCEPTED_WAITING_FOR_MINOR_REVISION,
        self::STATUS_TMP_VERSION_ACCEPTED_WAITING_FOR_MAJOR_REVISION,
        self::STATUS_ACCEPTED_FINAL_VERSION_SUBMITTED_WAITING_FOR_COPY_EDITORS_FORMATTING,
        self::STATUS_TMP_VERSION_ACCEPTED_AFTER_AUTHOR_MODIFICATION,
        self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION,
        self::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION,
        self::STATUS_NO_REVISION
    ];

    // Non présents dans le filtre de recherche

    public const OTHER_STATUS_CODE = [
        self::STATUS_OBSOLETE,
        self::STATUS_TMP_VERSION,
        self::STATUS_NEW_VERSION,
        self::STATUS_WAITING_FOR_COMMENTS,
        self::STATUS_DELETED,
        self::STATUS_REMOVED
    ];

    // exclude from a list of sorted papers for current volume
    public const DO_NOT_SORT_THIS_KIND_OF_PAPERS = [
        self::STATUS_DELETED,
        self::STATUS_ABANDONED,
        self::STATUS_REMOVED,
        self::STATUS_REFUSED
    ];

    // status priorities
    public const STATUS_DICTIONARY = [
        self::STATUS_SUBMITTED => 'submitted',
        self::STATUS_OK_FOR_REVIEWING => 'waitingForReviewing',
        self::STATUS_BEING_REVIEWED => 'underReview',
        self::STATUS_REVIEWED => 'reviewed pending editorial decision',
        self::STATUS_ACCEPTED => 'accepted',
        self::STATUS_PUBLISHED => 'published',
        self::STATUS_REFUSED => 'refused',
        self::STATUS_OBSOLETE => 'obsolete',
        self::STATUS_WAITING_FOR_MINOR_REVISION => 'pendingMinorRevision',
        self::STATUS_WAITING_FOR_MAJOR_REVISION => 'pendingMajorRevision',
        self::STATUS_WAITING_FOR_COMMENTS => 'pendingClarification',
        self::STATUS_TMP_VERSION => 'temporaryVersion',
        self::STATUS_NO_REVISION => 'revisionRequestAnswerWithoutAnyModifications',
        self::STATUS_NEW_VERSION => 'answerToRevisionRequestNewVersion',
        self::STATUS_DELETED => 'deleted',
        self::STATUS_ABANDONED => 'abandoned',
        self::STATUS_CE_WAITING_FOR_AUTHOR_SOURCES => "waitingForAuthorsSources",
        self::STATUS_CE_AUTHOR_SOURCES_DEPOSED => 'waitingForFormattingByTheJournal',
        self::STATUS_CE_WAITING_AUTHOR_FINAL_VERSION => "waitingForAuthorsFinalVersion",
        self::STATUS_CE_AUTHOR_FINAL_VERSION_DEPOSED => 'finalVersionSubmittedWaitingForValidation',
        self::STATUS_CE_REVIEW_FORMATTING_DEPOSED => 'formattingByJournalCompletedWaitingForAFinalVersion',
        self::STATUS_CE_AUTHOR_FORMATTING_DEPOSED => "formattingByAuthorCompletedWaitingForFinalVersion",
        self::STATUS_CE_READY_TO_PUBLISH => 'readyToPublish',
        self::STATUS_TMP_VERSION_ACCEPTED => "acceptedTemporaryVersionWaitingForAuthorsFinalVersion",
        self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_FINAL_VERSION => "acceptedWaitingForAuthorsFinalVersion",
        self::STATUS_ACCEPTED_WAITING_FOR_MAJOR_REVISION => 'acceptedWaitingForMajorRevision',
        self::STATUS_ACCEPTED_FINAL_VERSION_SUBMITTED_WAITING_FOR_COPY_EDITORS_FORMATTING =>
            'acceptedFinalVersionSubmittedWaitingForFormattingByCopyEditors',
        self::STATUS_TMP_VERSION_ACCEPTED_AFTER_AUTHOR_MODIFICATION =>
            "acceptedTemporaryVersionAfterAuthorsModifications",
        self::STATUS_TMP_VERSION_ACCEPTED_WAITING_FOR_MINOR_REVISION =>
            'acceptedTemporaryVersionWaitingForMinorRevision',
        self::STATUS_TMP_VERSION_ACCEPTED_WAITING_FOR_MAJOR_REVISION =>
            'acceptedTemporaryVersionWaitingForMajorRevision',
        self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION => "AcceptedWaitingForAuthorsValidation",
        self::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION => 'AcceptedWaitingForFinalPublication',
        self::STATUS_REMOVED => 'deletedByTheJournal',
    ];

    // status order (for sorting)
    public const EDITABLE_VERSION_STATUS = [
        self::STATUS_SUBMITTED,
        self::STATUS_OK_FOR_REVIEWING,
        self::STATUS_ACCEPTED,
        self::STATUS_CE_READY_TO_PUBLISH,
        self::STATUS_PUBLISHED,
        self::STATUS_CE_REVIEW_FORMATTING_DEPOSED,
        self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION,
        self::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION,
        self::STATUS_CE_AUTHOR_FINAL_VERSION_DEPOSED
    ];
    public const ACCEPTED_SUBMISSIONS = [
        self::STATUS_ACCEPTED,
        self::STATUS_CE_WAITING_FOR_AUTHOR_SOURCES,
        self::STATUS_CE_AUTHOR_SOURCES_DEPOSED,
        self::STATUS_CE_WAITING_AUTHOR_FINAL_VERSION,
        self::STATUS_CE_AUTHOR_FINAL_VERSION_DEPOSED,
        self::STATUS_CE_REVIEW_FORMATTING_DEPOSED,
        self::STATUS_CE_AUTHOR_FORMATTING_DEPOSED,
        self::STATUS_CE_READY_TO_PUBLISH,
        self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_FINAL_VERSION,
        self::STATUS_ACCEPTED_WAITING_FOR_MAJOR_REVISION,
        self::STATUS_TMP_VERSION_ACCEPTED,
        self::STATUS_ACCEPTED_FINAL_VERSION_SUBMITTED_WAITING_FOR_COPY_EDITORS_FORMATTING,
        self::STATUS_TMP_VERSION_ACCEPTED_AFTER_AUTHOR_MODIFICATION,
        self::STATUS_TMP_VERSION_ACCEPTED_WAITING_FOR_MINOR_REVISION,
        self::STATUS_TMP_VERSION_ACCEPTED_WAITING_FOR_MAJOR_REVISION
    ];
    public const NOT_LISTED_STATUS = [
        Episciences_Paper::STATUS_OBSOLETE,
        Episciences_Paper::STATUS_DELETED,
        Episciences_Paper::STATUS_REMOVED
    ];
    public const STATUS_WITH_EXPECTED_REVISION = [
        self::STATUS_WAITING_FOR_MINOR_REVISION,
        self::STATUS_WAITING_FOR_MAJOR_REVISION,
        self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_FINAL_VERSION,
        self::STATUS_ACCEPTED_WAITING_FOR_MAJOR_REVISION,
        self::STATUS_TMP_VERSION_ACCEPTED,
        self::STATUS_TMP_VERSION_ACCEPTED_WAITING_FOR_MINOR_REVISION,
        self::STATUS_TMP_VERSION_ACCEPTED_WAITING_FOR_MAJOR_REVISION
    ];
    /**
     * Statuses of a paper that the submission form replaces in place (same row) by a new version
     */
    public const STATUS_REPLACEABLE_IN_PLACE = [
        self::STATUS_SUBMITTED,
        self::STATUS_OK_FOR_REVIEWING,
    ];
    /** Sections of the page of a paper (panel ids), see paper/view.phtml */
    private const PAPER_VIEW_SECTION_REVISION_REQUESTS = 'answer';
    private const PAPER_VIEW_SECTION_COPY_EDITING = 'copy-editing';
    public const All_STATUS_WAITING_FOR_FINAL_VERSION = [
        self::STATUS_CE_REVIEW_FORMATTING_DEPOSED,
        self::STATUS_CE_WAITING_AUTHOR_FINAL_VERSION,
        self::STATUS_TMP_VERSION_ACCEPTED,
        self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_FINAL_VERSION,
        self::STATUS_CE_AUTHOR_FORMATTING_DEPOSED

    ];
    public const TITLE_TYPE = 'title';
    public const TYPE_TYPE = 'type';
    public const TYPE_SUBTYPE = 'subtype';
    public const TITLE_TYPE_INDEX = 0;
    public const TYPE_TYPE_INDEX = 1;
    public const TYPE_SUBTYPE_INDEX = 2;
    public const DEFAULT_TYPE_TITLE = 'preprint';

    public const TEXT_TYPE_TITLE = 'text';//arXiv
    public const ARTICLE_TYPE_TITLE = 'article';
    public const DATASET_TYPE_TITLE = 'dataset';
    public const SOFTWARE_TYPE_TITLE = 'software';
    public const DATA_PAPER_TYPE = 'dataPaper';
    public const OTHER_TYPE = 'other';
    public const TMP_TYPE_TITLE = 'temporary version';

    public const TMP_TYPE = 'temporaryVersion';

    public const CONFERENCE_PAPER_TYPE_TITLE = 'conferencepaper';
    public const CONFERENCE_TYPE = 'conferenceobject';
    public const WORKING_PAPER_TYPE_TITLE = 'workingpaper'; //Zenodo
    public const JOURNAL_TYPE_TITLE = 'journal'; //Zenodo
    public const REGULAR_ARTICLE_TYPE_TITLE = 'regulararticle';
    public const JOURNAL_ARTICLE_TYPE_TITLE = 'journalarticle';
    public const PUBLICATION_TYPE_TITLE = 'publication';// Zenodo
    public const MED_ARXIV_PREPRINT = 'hwp-article-coll';
    public const CRYPTOLOGY_TYPE = 'e-print';


    public const ENUM_TYPES = [
        self::DEFAULT_TYPE_TITLE,
        self::TEXT_TYPE_TITLE,
        self::ARTICLE_TYPE_TITLE,
        self::DATASET_TYPE_TITLE,
        self::DATA_PAPER_TYPE,
        self::OTHER_TYPE,
        self::TMP_TYPE_TITLE,
        self::CONFERENCE_PAPER_TYPE_TITLE,
    ];
    public const PREPRINT_TYPES = [
        self::DEFAULT_TYPE_TITLE,
        self::TEXT_TYPE_TITLE,
        self::WORKING_PAPER_TYPE_TITLE,
        self::MED_ARXIV_PREPRINT,
        self::CRYPTOLOGY_TYPE
    ];
    public const JSON_PATH_ABS_FILE = "$.database.current.graphical_abstract_file";
    public static array $_statusPriority = [
        self::STATUS_SUBMITTED => 0,
        self::STATUS_BEING_REVIEWED => 1,
        self::STATUS_REVIEWED => 2,
        self::STATUS_ACCEPTED => 3,
        self::STATUS_REFUSED => 3,
        self::STATUS_OBSOLETE => 3,
        self::STATUS_DELETED => 3,
        self::STATUS_PUBLISHED => 3,
        self::STATUS_WAITING_FOR_MINOR_REVISION => 2,
        self::STATUS_WAITING_FOR_MAJOR_REVISION => 2,
        self::STATUS_WAITING_FOR_COMMENTS => 2,
        self::STATUS_TMP_VERSION => 2
    ];
    public static array $_statusOrder = [
        self::STATUS_SUBMITTED => 0,
        self::STATUS_OK_FOR_REVIEWING => 1,
        self::STATUS_BEING_REVIEWED => 2,
        self::STATUS_REVIEWED => 3,
        self::STATUS_WAITING_FOR_MINOR_REVISION => 4,
        self::STATUS_WAITING_FOR_MAJOR_REVISION => 4,
        self::STATUS_WAITING_FOR_COMMENTS => 5,
        self::STATUS_TMP_VERSION => 6,
        self::STATUS_OBSOLETE => 7,
        self::STATUS_ACCEPTED => 8,
        self::STATUS_REFUSED => 9,
        self::STATUS_DELETED => 10,
        self::STATUS_PUBLISHED => 11,
    ];
    public static array $_statusLabel = [
        self::STATUS_SUBMITTED => 'soumis',
        self::STATUS_OK_FOR_REVIEWING => 'en attente de relecture',
        self::STATUS_BEING_REVIEWED => 'en cours de relecture',
        self::STATUS_REVIEWED => 'évalué - en attente de décision éditoriale',
        self::STATUS_ACCEPTED => 'accepté',
        self::STATUS_PUBLISHED => 'publié',
        self::STATUS_REFUSED => 'refusé',
        self::STATUS_OBSOLETE => 'obsolète',
        self::STATUS_WAITING_FOR_MINOR_REVISION => 'en attente de modifications mineures',
        self::STATUS_WAITING_FOR_MAJOR_REVISION => 'en attente de modifications majeures',
        self::STATUS_WAITING_FOR_COMMENTS => 'en attente d\'éclaircissements',
        self::STATUS_TMP_VERSION => 'version temporaire',
        self::STATUS_NO_REVISION => 'réponse à une demande de modifications : pas de modifications',
        self::STATUS_NEW_VERSION => 'réponse à une demande de modifications: nouvelle version',
        self::STATUS_DELETED => 'supprimé',
        self::STATUS_ABANDONED => 'abandonné',
        self::STATUS_CE_WAITING_FOR_AUTHOR_SOURCES => 'copy ed : en attente des sources auteurs',
        self::STATUS_CE_AUTHOR_SOURCES_DEPOSED => 'copy ed. : en attente de la mise en forme par la revue',
        self::STATUS_CE_WAITING_AUTHOR_FINAL_VERSION => 'copy ed : en attente de la version finale auteur',
        self::STATUS_CE_AUTHOR_FINAL_VERSION_DEPOSED => 'copy ed : version finale déposée en attente de validation',
        self::STATUS_CE_REVIEW_FORMATTING_DEPOSED => 'copy ed : mise en forme par la revue terminée, en attente de la version finale',
        self::STATUS_CE_AUTHOR_FORMATTING_DEPOSED => "copy ed : mise en forme par l'auteur terminée, en attente de la version finale",
        self::STATUS_CE_READY_TO_PUBLISH => 'copy ed : prêt à publier',
        self::STATUS_TMP_VERSION_ACCEPTED => 'version temporaire acceptée, en attente de la version finale',
        self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_FINAL_VERSION => "accepté - en attente de la version finale de l'auteur",
        self::STATUS_ACCEPTED_WAITING_FOR_MAJOR_REVISION => 'accepté, en attente de modifications majeures',
        self::STATUS_ACCEPTED_FINAL_VERSION_SUBMITTED_WAITING_FOR_COPY_EDITORS_FORMATTING => 'Accepté - version finale soumise, en attente de la mise en forme par la revue',
        self::STATUS_TMP_VERSION_ACCEPTED_AFTER_AUTHOR_MODIFICATION => "version temporaire acceptée après modification de l'auteur",
        self::STATUS_TMP_VERSION_ACCEPTED_WAITING_FOR_MINOR_REVISION => 'version temporaire acceptée, en attente des modifications mineures',
        self::STATUS_TMP_VERSION_ACCEPTED_WAITING_FOR_MAJOR_REVISION => 'version temporaire acceptée, en attente des modifications majeures',
        self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION => "accepté - en attente de validation par l'auteur",
        self::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION => "approuvé - en attente de publication",
        self::STATUS_REMOVED => 'supprimé par la revue',
    ];
    public static array $_noEditableStatus = [
        self::STATUS_PUBLISHED,
        self::STATUS_REFUSED,
        self::STATUS_REMOVED,
        self::STATUS_DELETED,
        self::STATUS_OBSOLETE,
        self::STATUS_ABANDONED
    ];
    public static array $_canBeAssignedDOI = [
        self::STATUS_ACCEPTED,
        self::STATUS_CE_WAITING_FOR_AUTHOR_SOURCES,
        self::STATUS_CE_AUTHOR_SOURCES_DEPOSED,
        self::STATUS_CE_WAITING_AUTHOR_FINAL_VERSION,
        self::STATUS_CE_AUTHOR_FINAL_VERSION_DEPOSED,
        self::STATUS_CE_REVIEW_FORMATTING_DEPOSED,
        self::STATUS_CE_AUTHOR_FORMATTING_DEPOSED,
        self::STATUS_CE_READY_TO_PUBLISH,
        self::STATUS_PUBLISHED,
        self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_FINAL_VERSION,
        self::STATUS_ACCEPTED_FINAL_VERSION_SUBMITTED_WAITING_FOR_COPY_EDITORS_FORMATTING,
        self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION,
        self::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION,
        self::STATUS_TMP_VERSION_ACCEPTED
    ];
    public static array $validMetadataFormats = ['bibtex', 'tei', 'dc', 'datacite', 'openaire', 'crossref', 'doaj', 'zbjats', 'json'];
    /**
     * True as soon as the paper's repository has a hooks class, whatever that
     * class implements. It is NOT a capability, and reading it as one is what
     * broke the article download for arXiv and HAL: ask hasFilesEnrichment(),
     * hasConceptIdentifier() or Episciences_Repositories::handlesOwnEnrichment()
     * what the repository can actually do.
     *
     * No caller is left in the codebase; kept only because it is public.
     *
     * @deprecated Use the capability methods above, or
     *             Episciences_Repositories::hasHook($paper->getRepoid()) when the
     *             mere existence of a hooks class really is the question.
     * @var bool|null
     */
    public $hasHook;
    /**
     * Deadline of the pending revision request, set by setRevisionDeadline() or by the controllers
     * @var string|null
     */
    public $_revisionDeadline = null;
    /**
     * Files of a temporary version, set by processTmpVersion()
     */
    public ?array $tmpFiles = null;
    protected array $_type = [self::TITLE_TYPE => self::DEFAULT_TYPE_TITLE, self::TYPE_TYPE => self::DEFAULT_TYPE_TITLE];
    /**
     * @var int
     */
    private $_docId;
    /**
     * @var int
     */
    private $_paperId = 0;
    /**
     * @var string
     */
    private string $_doi = '';
    private $_version;
    private $_rvId = 0;
    private $_vId = 0;
    private $_sId = 0;
    private $_uId;
    private $_status = 0;
    private $_identifier;
    private $_repoId = 0;
    private $_record;
    private $_document;
    private ?array $_document_private = null;
    /**
     * Pour vérifier si les versions (autres archives (exp Zenodo)) sont liées entre elles.
     * @var string
     */
    private $_concept_identifier;
    private $_when;
    private $_submission_date;
    private $_modification_date;
    /**
     * @var string
     */
    private $_publication_date;
    private $_settings;
    private $_otherVolumes;
    private ?Episciences_Volume $_primaryVolume = null;
    private bool $_primaryVolumeLoaded = false;
    private $_withxsl = true;
    /**
     * @var array
     */
    private $_versionsIds;
    /** @var array<int, array<int, Episciences_Paper>> previous versions, by filter: 1 with the temporary versions, 0 without */
    private array $_previousVersions = [];
    private $_metadata;
    /** @var Episciences_User */
    private $_submitter;
    private $_xslt;
    private $_xml;
    private $_docUrl;
    private $_paperUrl;
    private $_solrData = [];
    private $_history;
    private $_latestVersionId;
    /** @var Episciences_Paper|false|null false until computed, see findLatestVersionForAssignmentCheck() */
    private Episciences_Paper|false|null $_latestVersionForAssignmentCheck = false;
    private $_suggestedEditors;
    /** @var Episciences_Editor[] $_editors */
    private $_editors = [];
    private $_suggestedReviewers;
    /** @var Episciences_Reviewer[] $_reviewers */
    private $_reviewers;
    private $_invitations;
    private $_comments;
    private $_ratingGrid;
    private $_ratings;
    private $_reports;
    /** @var Episciences_CopyEditor[] $_copyEditors */
    private $_copyEditors;
    /** @var Episciences_User[] $_coAuthors */
    private $_coAuthors;
    /** @var Array [Episciences_Paper_Conflict] */
    private $_conflicts = []; // defines whether the paper has been submitted or imported
    /**
     * Position in volume
     * @var null | int
     */
    private $_position; // @see self::setRepoid()
    private $_files;
    private $_datasets;

    // variable for the export Enrichment
    /** @var string */
    private $_flag = 'submitted';
    private $_authors;
    /** @var Episciences_Paper_Licence $_licence */
    private $_licence;
    /** @var Episciences_Paper_Projects $_fundings */
    private $_fundings;

    /** @var array<string, array<int, array<string, mixed>>> references returned by the API, by PDF URL */
    private array $bibRefByUrl = [];
    private bool $bibRefUnavailable = false;
    /** @var list<FundingReference>|null normalized fundings, valid while the paper_projects rows ($_fundingReferencesSource) are unchanged */
    private ?array $_fundingReferences = null;
    private ?array $_fundingReferencesSource = null;
    /** @var Episciences_Paper_Dataset $_linkedData */

    private array $_linkedData;
    private ?string $_password = null;
    private ?array $_data_descriptors = null;

    /**
     * Episciences_Paper constructor.
     * @param array|null $options
     * @throws Zend_Db_Statement_Exception
     */
    public function __construct(array $options = null)
    {
        if (is_array($options)) {
            $this->setOptions($options);
        }
    }

    /**
     * set paper options
     * @param array $options
     * @return $this
     * @throws DOMException
     * @throws Zend_Db_Statement_Exception
     */
    public function setOptions(array $options): self
    {
        $classMethods = get_class_methods($this);

        foreach ($options as $key => $value) {

            $key = strtolower($key);
            $method = 'set' . ucfirst($key);
            if (in_array($method, $classMethods, true)) {
                if ($method === 'setRecord') {
                    // if method is setRecord, wait before running it
                    $record = $value;
                } else {
                    if (($key === 'type') && $value) {
                        try {
                            $value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
                        } catch (JsonException $e) {
                            trigger_error($e->getMessage());
                        }
                    }
                    $this->$method($value);
                }
            }
        }

        if (isset($record)) {
            $this->setRecord($record);
        }

        return $this;
    }

    /**
     * @param int $rvid
     * @param Episciences_Paper $paper
     * @return array
     * @throws Zend_Exception
     */
    public static function createPaperDoi(int $rvid, Episciences_Paper $paper): array
    {
        // if a DOI exists, do not update
        if (($paper->hasDoi()) || (!$paper->canBeAssignedDOI())) {
            trigger_error('No DOI assigned because paper ' . $paper->getDoi() . ' has a DOI.', E_USER_WARNING);
            return ['doi' => $paper->getDoi(), 'resUpdateDoi' => 0, 'resUpdateDoiQueue' => 0];
        }

        $doiSettings = Episciences_Review_DoiSettingsManager::findByJournal($rvid);
        $doi = $doiSettings->createDoiWithTemplate($paper);

        if ($doi == '') {
            return ['doi' => $doi, 'resUpdateDoi' => 0, 'resUpdateDoiQueue' => 0];
        }

        $resUpdateDoi = Episciences_PapersManager::updateDoi($doi, $paper->getPaperid());

        if ($resUpdateDoi === 0) {
            return ['doi' => $doi, 'resUpdateDoi' => 0, 'resUpdateDoiQueue' => 0];
        }

        $doiQueue = new Episciences_Paper_DoiQueue(['paperid' => $paper->getPaperid(), 'doi_status' => Episciences_Paper_DoiQueue::STATUS_ASSIGNED]);
        $resUpdateDoiQueue = Episciences_Paper_DoiQueueManager::add($doiQueue);

        $paper->log(Episciences_Paper_Logger::CODE_DOI_ASSIGNED, null, ['DOI' => $doi]);


        return ['doi' => $doi, 'resUpdateDoi' => $resUpdateDoi, 'resUpdateDoiQueue' => $resUpdateDoiQueue];
    }

    /**
     * @return bool
     */
    public function hasDoi(): bool
    {
        return $this->getDoi() != '';
    }

    /**
     * @return mixed
     */
    public function getDoi($withPrefix = false)
    {
        if ($withPrefix && $this->_doi !== '') {
            return Episciences_DoiTools::DOI_ORG_PREFIX . $this->_doi;
        }
        return $this->_doi;
    }


    /**
     * @param string|null $doi
     * @return $this
     */
    public function setDoi(string $doi = null): self
    {
        $this->_doi = !$doi ? '' : $doi;
        return $this;
    }

    public function canBeAssignedDOI()
    {
        if (in_array($this->getStatus(), self::$_canBeAssignedDOI, true)) {
            return true;
        }

        return false;
    }

    /**
     * @return int
     */
    public function getStatus(): int
    {
        return $this->_status;
    }

    /**
     * @param $status
     * @return $this
     */
    public function setStatus($status): self
    {
        $this->_status = (int)$status;
        return $this;
    }

    /**
     * @return int
     */
    public function getPaperid(): int
    {
        return $this->_paperId;
    }

    /**
     * @param $id
     * @return $this
     */
    public function setPaperid($id): self
    {
        $this->_paperId = (int)$id;
        $this->_latestVersionForAssignmentCheck = false;
        return $this;
    }

    /**
     * @param $action
     * @param int|null $uid
     * @param array<string, mixed>|string|null $detail
     * @param string|null $date
     * @return bool
     * @throws Zend_Db_Adapter_Exception
     */
    public function log($action, $uid = null, $detail = null, $date = null): bool
    {
        $paperId = $this->getPaperid();
        $docId = $this->getDocid();
        if ($paperId && $docId) {
            $detail = (is_array($detail)) ? Zend_Json::encode($detail) : $detail;
            Episciences_Paper_Logger::log($this->getPaperid(), $this->getDocid(), $action, $uid, $detail, $date, $this->getRvid());

            if ($action === Episciences_Paper_Logger::CODE_STATUS) {
                $this->postPaperStatus();
                $this->enqueueNextRevalidationForStatus();
            }

            return true;
        }

        return false;
    }

    /**
     * @return mixed
     */
    public function getDocid()
    {
        return $this->_docId;
    }

    /**
     * @param $id
     * @return $this
     */
    public function setDocid($id): self
    {
        $this->_docId = (int)$id;
        $this->_latestVersionForAssignmentCheck = false;
        return $this;
    }

    /**
     * @return int
     */
    public function getRvid(): int
    {
        return $this->_rvId;
    }

    /**
     * @param $id
     * @return $this
     */
    public function setRvid($id): self
    {
        $this->_rvId = (int)$id;
        return $this;
    }

    /**
     * @param string $format
     * @return string
     */
    public static function getEarliestPublicationDate(string $format = 'Y-m-d'): string
    {
        $earliestPublicationDate = Episciences_PapersManager::getEarliestPublicationDate();

        if ($earliestPublicationDate === '') {
            // silly default
            $earliestPublicationDate = '1970-01-01 00:00:00';
        }

        try {
            $earliestPublicationDateObj = new DateTime($earliestPublicationDate);
            $earliestPublicationDateFormatted = $earliestPublicationDateObj->format($format);
        } catch (Exception $exception) {
            $earliestPublicationDateFormatted = '1970-01-01';
        }
        return $earliestPublicationDateFormatted;
    }

    /**
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    public function toArray(): array
    {
        $result = [];
        $result['uid'] = $this->getUid();
        $result['docId'] = $this->getDocid();
        $result['doi'] = $this->getDoi();
        $result['paperId'] = $this->getPaperid();
        $result['rvId'] = $this->getRvid();
        $result['date'] = $this->getWhen();
        $result['vId'] = $this->getVid();
        $result['sId'] = $this->getSid();
        $result['status'] = $this->getStatus();
        $result['identifier'] = $this->getIdentifier();
        $result['repoId'] = $this->getRepoid();
        $result['record'] = $this->getRecord();
        $result['xml'] = $this->getXml();
        $result['xslt'] = $this->getXslt();
        $result['metadata'] = $this->getAllMetadata();
        $result['submitter'] = $this->getSubmitter();
        $result['oaLink'] = $this->getOALink();
        $result['publication_date'] = $this->getPublication_date();

        if ($this->_ratings) {
            $result['averageRating'] = $this->getAverageRating();
            $ratings = $this->_ratings;
            /** @var Episciences_Rating_Report $rating */
            foreach ($ratings as &$rating) {
                $rating = $rating->toArray();
            }
            unset($rating);
            $result['ratings'] = $ratings;
        }

        if ($this->_reviewers) {
            $reviewers = $this->_reviewers;
            foreach ($reviewers as &$reviewer) {
                $reviewer = $reviewer->toArray();
            }
            unset($reviewer);
            $result['reviewers'] = $reviewers;
        }

        if ($this->_editors) {
            $editors = $this->_editors;
            foreach ($editors as &$editor) {
                $editor = $editor->toArray();
            }
            unset($editor);
            $result['editors'] = $editors;
        }

        if (isset($this->_latestVersionId) && $this->_latestVersionId) {
            $result['latestVersionId'] = $this->_latestVersionId;
        }

        if ($this->hasConceptIdentifier() && isset($this->_concept_identifier)) {
            $result['concept_identifier'] = $this->getConcept_identifier();
        }

        return $result;
    }

    /**
     * @return mixed
     */
    public function getUid()
    {
        return $this->_uId;
    }

    /*
     * A paper object, as an array, with only public information
     */

    /**
     * @param $id
     * @return $this
     */
    public function setUid($id): self
    {
        $this->_uId = (int)$id;
        return $this;
    }

    /**
     * @return mixed
     */
    public function getWhen()
    {
        return $this->_when;
    }

    /**
     * @param $when
     * @return $this
     */
    public function setWhen($when = null): self
    {
        $this->_when = $when ?: new Zend_Db_Expr('NOW()');
        return $this;
    }

    /**
     * @return int
     */
    public function getVid(): int
    {
        return $this->_vId;
    }

    /**
     * @param $id
     * @return $this
     */
    public function setVid($id = 0): self
    {
        $newVid = (int)$id;

        if ($newVid !== $this->_vId) {
            // the memoised volume belongs to the previous VID
            $this->resetPrimaryVolume();
        }

        $this->_vId = $newVid;
        return $this;
    }

    /**
     * @return int
     */
    public function getSid(): int
    {
        return $this->_sId;
    }

    /**
     * @param $id
     * @return $this
     */
    public function setSid($id): self
    {
        $this->_sId = (int)$id;
        return $this;
    }

    /**
     * @return string
     */
    public function getIdentifier(): string
    {
        // The suffix stored for a refused paper submitted again is never part of the repository identifier,
        // whatever the current status of the paper (e.g. a previous version made obsolete)
        return self::stripRefusedSuffix((string)$this->_identifier);
    }

    /**
     * Identifier as stored in the database, with the suffix of a refused paper submitted again if any
     */
    public function getStoredIdentifier(): string
    {
        return (string)$this->_identifier;
    }

    public static function stripRefusedSuffix(string $identifier): string
    {
        return str_ends_with($identifier, self::REFUSED_IDENTIFIER_SUFFIX)
            ? substr($identifier, 0, -strlen(self::REFUSED_IDENTIFIER_SUFFIX))
            : $identifier;
    }

    /**
     * @param $identifier
     * @return $this
     */
    public function setIdentifier($identifier): self
    {
        $this->_identifier = trim($identifier);
        return $this;
    }

    /**
     * @return int
     */
    public function getRepoid(): int
    {
        return $this->_repoId;
    }

    /**
     * @param $repoId
     * @return $this
     */
    public function setRepoid($repoId): self
    {
        $this->_repoId = (int)$repoId;

        $this->hasHook = !empty(Episciences_Repositories::hasHook($this->getRepoid()));

        return $this;
    }

    /**
     * @return mixed
     */
    public function getRecord()
    {
        return $this->_record;
    }

    /**
     * @param $record
     * @return $this
     * @throws DOMException
     */
    public function setRecord($record): self
    {
        $this->_record = $record;

        // if script is run from shell, do not updateXML
        if (PHP_SAPI !== 'cli' && $this->getWithxsl()) {
            $this->updateXml();
        }

        return $this;
    }

    /**
     * @return mixed
     */
    public function getXml()
    {
        return $this->_xml;
    }

    /**
     * @param mixed $xml
     */
    public function setXml($xml): void
    {
        $this->_xml = $xml;
    }

    /**
     * @return mixed
     */
    public function getXslt()
    {
        return $this->_xslt;
    }

    /**
     * @param $xml
     * @param string $theme
     * @return $this
     * @throws Exception
     */
    public function setXslt($xml, string $theme = 'full_paper', array $params = []): self
    {
        $this->_xslt = Ccsd_Tools::xslt($xml, APPLICATION_PUBLIC_PATH . '/xsl/' . $theme . '.xsl', $params);
        return $this;
    }

    /**
     * fetch all metadata
     * @return mixed
     */
    public function getAllMetadata()
    {
        if (!$this->_metadata && $this->getRecord()) {
            $this->setMetadata($this->getRecord());
        }

        return $this->_metadata;
    }

    /**
     * @return Episciences_User
     */
    public function getSubmitter(): \Episciences_User
    {
        if (empty($this->_submitter) && $this->getUid()) {
            $this->loadSubmitter();
        }
        if (!$this->_submitter) {
            // this is to handle development and test databases inconsistencies
            $this->_submitter = new Episciences_User();
        }
        return $this->_submitter;
    }

    /**
     * @param bool $withCAS
     * @return bool
     */

    public function loadSubmitter($withCAS = true): bool
    {
        if (!$this->getUid()) {
            return false;
        }

        $submitter = new Episciences_User;
        $findMethod = ($withCAS) ? 'findWithCas' : 'find';
        if ($submitter->$findMethod($this->getUid())) {
            $this->_submitter = $submitter;
        }
        return true;
    }

    /**
     * @return bool|mixed
     */
    public function getOALink()
    {
        if ($this->_repoId && $this->_identifier) {
            return Episciences_Repositories::getDocUrl($this->_repoId, $this->getIdentifier(), record: (string)$this->getRecord());
        }

        return false;
    }

    /**
     * URL of the document page in its repository. A temporary version has no page of its own: the link leads
     * to the repository version it was made from (e.g. 2.01 => version 2).
     * @return mixed
     * @throws Zend_Db_Statement_Exception
     */
    public function getDocUrl()
    {
        if (!$this->_docUrl) {

            $paper = $this->isTmp() ? $this->findLatestRepositoryVersion() : $this;

            if ($paper) {
                $this->setDocUrl(Episciences_Repositories::getDocUrl(
                    $paper->getRepoid(),
                    $paper->getIdentifier(),
                    $paper->getVersion(),
                    record: (string)$paper->getRecord()
                ));
            } else {
                trigger_error('The original version no longer exists!?');
            }

        }

        return $this->_docUrl;
    }

    /**
     * Latest version of this paper submitted from a repository, up to this version.
     * Not based on getPreviousVersions(), which builds every version and excludes the ones with the same date.
     * @return Episciences_Paper|null
     * @throws Zend_Db_Statement_Exception
     */
    protected function findLatestRepositoryVersion(): ?Episciences_Paper
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()
            ->from(T_PAPERS)
            ->where('PAPERID = ?', $this->getPaperid())
            ->where('REPOID != 0')
            ->order(['WHEN DESC', 'DOCID DESC'])
            ->limit(1);

        // Inclusive: a temporary version not saved yet still has the date of the version it was copied from
        if ($this->getWhen()) {
            $select->where('`WHEN` <= ?', $this->getWhen());
        }

        // `WHEN` is precise to the second: a later version may have the same date
        if ($this->getDocid()) {
            $select->where('DOCID < ?', $this->getDocid());
        }

        $row = $db->fetchRow($select);

        // Only the repository, the identifier and the version are read: no need to build the XML
        return $row ? new Episciences_Paper(['withxsl' => false] + $row) : null;
    }

    /**
     * @param $url
     * @return $this
     */
    public function setDocUrl($url): self
    {
        $this->_docUrl = $url;
        return $this;
    }

    /**
     * @return bool
     */
    public function isTmp(): bool
    {
        return ($this->getRepoid() === 0);
    }

    /**
     *  return version number
     * @return float
     */
    public function getVersion(): float
    {
        return $this->_version;
    }

    /**
     * @param $version
     * @return $this
     */
    public function setVersion($version): self
    {
        $this->_version = (float)$version;
        return $this;
    }

    /**
     * fetch article in given format
     * @param string $format
     * @param int|null $version
     * @return string|false|null null when the export failed (e.g. JSON v2)
     * @throws InvalidArgumentExceptionAlias
     */
    public function get(string $format = 'tei', int $version = null)
    {
        $format = strtolower(trim($format));
        $method = 'get' . ucfirst($format);

        if ($format === 'json' && $version === 2) {
            $method .= 'V2';
        }

        if (!self::isValidMetadataFormat($format)) {
            return false;
        }

        if (!method_exists($this, $method) && !method_exists(Export::class, $method)) {
            return false;
        }

        // One entry per version (the title, the authors or the version number differ from one version to
        // the other), dropped for every version of the paper at once (see deleteMetadataCache())
        $cache = self::createMetadataCache();
        $metadataCache = $this->metadataCacheItem($cache, $method);

        if ($metadataCache->isHit()) {
            return $metadataCache->get();
        }

        if (method_exists($this, $method)) {
            $getOutput = $this->$method();
        } else {
            $getOutput = Export::$method($this);
        }

        // Do not cache a failed export (e.g. toJson() returning null): it would be served until expiry
        if ($getOutput !== null) {
            $metadataCache->set($getOutput);
            $metadataCache->expiresAfter($this->isPublished() ? self::CACHE_EXPIRE_METADATA_PUBLISHED : self::CACHE_EXPIRE_METADATA_UNPUBLISHED);
            $cache->save($metadataCache);
        }

        return $getOutput;


    }

    /**
     * Drop cached metadata of every version of a paper (see get()), so that the next call builds them again
     *
     * @param string ...$methods methods whose output is cached, e.g. "getCrossref", "getJsonV2"
     */
    public static function deleteMetadataCache(int $paperId, string ...$methods): void
    {
        self::createMetadataCache()->invalidateTags(array_map(
            static fn(string $method): string => self::metadataCacheTag($paperId, $method),
            $methods
        ));
    }

    /**
     * Drop every cached metadata of every version of a paper, e.g. after its authors changed
     */
    public static function deleteAllMetadataCache(int $paperId): void
    {
        self::createMetadataCache()->invalidateTags([self::metadataCacheTag($paperId)]);
    }

    private static function createMetadataCache(): TagAwareAdapter
    {
        return new TagAwareAdapter(new FilesystemAdapter(self::CACHE_CLASS_NAMESPACE, 0, CACHE_PATH_METADATA));
    }

    /**
     * Cache item of this version for a method, tagged with its paper and with its paper and method
     */
    private function metadataCacheItem(TagAwareAdapter $cache, string $method): CacheItem
    {
        $paperId = $this->getPaperid();
        $item = $cache->getItem($paperId . '-' . (int)$this->getDocid() . '-' . $method);
        $item->tag([self::metadataCacheTag($paperId), self::metadataCacheTag($paperId, $method)]);

        return $item;
    }

    private static function metadataCacheTag(int $paperId, string $method = ''): string
    {
        return 'paper-' . $paperId . ($method === '' ? '' : '-' . $method);
    }

    /**
     * @param string $format
     * @return bool
     */
    public static function isValidMetadataFormat(string $format): bool
    {
        return in_array($format, self::$validMetadataFormats);
    }

    /**
     * @return bool
     */
    public function isPublished(): bool
    {
        return ($this->getStatus() === self::STATUS_PUBLISHED);
    }

    /**
     * save paper to database
     * @return bool
     * @throws Zend_Db_Adapter_Exception
     * @throws InvalidArgumentExceptionAlias
     */
    public function save(): bool
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $docId = $this->getDocid();

        $type = $this->getType();

        if ($type) {
            try {
                $type = $this->getType() ? json_encode($this->getType(), JSON_THROW_ON_ERROR) : $this->getType();
            } catch (JsonException $e) {
                trigger_error($e->getMessage());
            }
        }

        if (!$docId) {
            // INSERT

            $data = [
                'PAPERID' => $this->getPaperid(),
                'DOI' => $this->getDoi(),
                'VERSION' => $this->getVersion(),
                'RVID' => $this->getRvid(),
                'VID' => $this->getVid(),
                'SID' => $this->getSid(),
                'UID' => $this->getUid(),
                'STATUS' => $this->getStatus(),
                'IDENTIFIER' => $this->getIdentifier(),
                'REPOID' => $this->getRepoid(),
                'RECORD' => $this->getRecord(),
                'WHEN' => new Zend_Db_Expr('NOW()'),
                'SUBMISSION_DATE' => ($this->getSubmission_date()) ?: new Zend_Db_Expr('NOW()'),
                'MODIFICATION_DATE' => new Zend_Db_Expr('NOW()'),
                'FLAG' => $this->getFlag(),
                'PASSWORD' => $this->getPassword(),
                'TYPE' => $type
            ];

            try {
                $document = $this->toJson();
            } catch (Zend_Db_Statement_Exception $e) {
                $document = null;
                trigger_error($e->getMessage());
            }

            $data['DOCUMENT'] = $document;

            if ($this->getPublication_date()) {
                $data['PUBLICATION_DATE'] = $this->getPublication_date();
            } elseif ($this->getStatus() === self::STATUS_PUBLISHED) {
                $data['PUBLICATION_DATE'] = new Zend_Db_Expr('NOW()');
            }

            if ($this->getConcept_identifier()) {
                $data['CONCEPT_IDENTIFIER'] = $this->getConcept_identifier();
            }

            if ($db?->insert(T_PAPERS, $data)) {
                $this->setDocid($db?->lastInsertId());
                if (!$this->getPaperid()) {
                    $this->setPaperid($this->getDocid());
                    $this->save();

                    // insert licence when save paper; the license of the other repositories comes from the enrichment
                    if (Episciences_Paper_LicenceManager::hasLicenceApi($this->getRepoid())) {
                        try {
                            $callArrayResp = Episciences_Paper_LicenceManager::getApiResponseByRepoId($this->getRepoid(), $this->getIdentifier(), $this->getVersion());
                            Episciences_Paper_LicenceManager::insertLicenceFromApiByRepoId($this->getRepoid(), $callArrayResp, $this->getDocid(), $this->getIdentifier());

                        } catch (\GuzzleHttp\Exception\GuzzleException|JsonException $e) {
                            trigger_error($e->getMessage());
                        }
                    }
                } else {
                    // keep linkeddata and insert line with the new doc id
                    Episciences_Paper_DatasetsManager::updateAllByDocId($this);
                    $this->setPosition($this->applyPositioningStrategy());
                    // the license is stored per docid: fetched from the repository like for a first version (tmp version: copied)
                    (new NewVersionLicense())->import($this);
                }

                return true;
            }

            return false;
        }

// UPDATE
        $data = [
            'PAPERID' => $this->getPaperid(),
            'DOI' => $this->getDoi(),
            'VERSION' => $this->getVersion(),
            'VID' => $this->getVid(),
            'SID' => $this->getSid(),
            'STATUS' => $this->getStatus(),
            'REPOID' => $this->getRepoid(),
            'RECORD' => $this->getRecord(),
            'SUBMISSION_DATE' => $this->getSubmission_date(),
            'MODIFICATION_DATE' => new Zend_Db_Expr('NOW()'),
            'FLAG' => $this->getFlag(),
            'PASSWORD' => $this->getPassword(),
            'TYPE' => $type
        ];

        // Keep the suffix of a refused paper submitted again: the identifier belongs to its new submission
        if ($this->getStoredIdentifier()) {
            $data['IDENTIFIER'] = $this->getStoredIdentifier();
        }
        if ($this->getPublication_date()) {
            $data['PUBLICATION_DATE'] = $this->getPublication_date();
        }

        if ($this->getConcept_identifier()) {
            $data['CONCEPT_IDENTIFIER'] = $this->getConcept_identifier();
        }

        $this->setPosition($this->applyPositioningStrategy());

        try {
            $document = $this->toJson();
        } catch (Zend_Db_Statement_Exception $e) {
            $document = null;
            trigger_error($e->getMessage());
        }

        // Keep the stored document rather than wiping it when generation fails
        if ($document !== null) {
            $data['DOCUMENT'] = $document;
        }

        if (!$db?->update(T_PAPERS, $data, ['DOCID = ?' => $docId])) {
            return false;
        }

        // Enqueue Next.js cache revalidation for article metadata update
        $journal = Episciences_ReviewsManager::find($this->getRvid());
        if ($journal !== false) {
            \Episciences\Next\RevalidationService::enqueueTag($journal->getCode(), "article-{$docId}");
        }

        return true;
    }

    public function getType(): array
    {
        return $this->_type;
    }

    /**
     * @param array|null $type
     * @return $this
     */

    public function setType(array $type = null): \Episciences_Paper
    {
        if (!empty($type)) {
            $this->_type = $type;
        } else {
            $this->_type = [self::TITLE_TYPE => self::DEFAULT_TYPE_TITLE];
        }
        return $this;
    }

    /**
     * @return string|null
     * @throws Zend_Db_Statement_Exception
     */

    public function toJson(): ?string
    {
        $sSection = null;
        $citedBy = null;
        $classifications = null;
        $sVolume = null;

        $journal = Episciences_ReviewsManager::find($this->getRvid());

        $serializer = new Serializer([new ObjectNormalizer()], [new XmlEncoder(), new JsonEncoder(new JsonEncode(['json_encode_options' => JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE]))]);
        // from crossref template
        $crossRefXml = Episciences_Paper_XmlExportManager::getXmlCleaned(Episciences_Paper_XmlExportManager::xmlExport($this, Episciences_Paper_XmlExportManager::CROSSREF_FORMAT));

        if ($crossRefXml === '') {
            // The Crossref export failed to produce well-formed XML: nothing to serialize
            AppRegistry::getMonoLogger()?->warning(sprintf('[DOCID %s] toJson(): empty Crossref XML export', $this->getDocid()));
            return null;
        }

        $crossRefXml = str_replace(array("jats:p", "jats:"), array("value", ""), Episciences_Tools::spaceCleaner($crossRefXml));
        $xmlToArray = $serializer->decode($crossRefXml, "xml");

        $this->completeInfoLicense($xmlToArray);

        if ($this->isTmp()) {
            $this->processTmpVersion($this);
        }

        $xmlToArray = $this->processDatasetsToJson($xmlToArray);
        $fundingReferences = $this->getFundingReferences();
        $this->processProjects($xmlToArray, $fundingReferences);
        $sPreviousVersions = $this->getPreviousVersionsToJson($journal);

        if ($this->getDocid()) {
            $citations = Episciences_Paper_CitationsManager::getCitationByDocId($this->getDocid());
            if (!empty($citations)) {
                $citedBy = $citations;
            }

            $classifications = $this->getClassifications(true);
        }

        if ($this->getVid()) {
            $oVolume = $this->getPrimaryVolume();
            if ($oVolume) {
                $sVolume = [
                    'id' => $oVolume->getVid() ?: null,
                    'position' => $oVolume->getPosition(),
                    'number' => $oVolume->getVol_num(),
                    'year' => $oVolume->getVol_year(),
                    'has_proceedings' => isset($xmlToArray[Episciences_Paper_XmlExportManager::BODY_KEY][Episciences_Paper_XmlExportManager::CONFERENCE_KEY]),
                    'titles' => $oVolume->getTitles(),
                    'descriptions' => $oVolume->getDescriptions(),
                    'bibliographical_references' => $oVolume->getBib_reference(),
                    'settings' => [
                        'is_current_issue' => (int)$oVolume->getSetting($oVolume::SETTING_CURRENT_ISSUE) === 1,
                        'is_special_issue' => (int)$oVolume->getSetting($oVolume::SETTING_SPECIAL_ISSUE) === 1,
                        'is_open' => (int)$oVolume->getSetting($oVolume::SETTING_STATUS) === 1
                    ],
                ];
            }
        }

        if ($this->getSid()) {
            $oSection = Episciences_SectionsManager::find($this->getSid());
            if ($oSection) {
                $sSection = [
                    'id' => $oSection->getSid(),
                    'position' => $oSection->getPosition(),
                    'titles' => $oSection->getTitles(),
                    'descriptions' => $oSection->getDescriptions(),
                    'settings' => [
                        'is_open' => (int)$oSection->getSetting($oSection::SETTING_STATUS) === $oSection::SECTION_OPEN_STATUS
                    ]
                ];
            }
        }
        $extraData = [

            Episciences_Paper_XmlExportManager::JOURNAL_ARTICLE_KEY => [
                'keywords' => $this->getMetadata('subjects'),
                'title_translations' => $this->getMetadata('title_translations')
            ],
            Episciences_Paper_XmlExportManager::DATABASE_KEY => [
                'current' => [
                    'mainPdfUrl' => $this->getMainPaperUrl(),
                    'original_language' => $xmlToArray[Episciences_Paper_XmlExportManager::BODY_KEY][Episciences_Paper_XmlExportManager::JOURNAL_KEY][Episciences_Paper_XmlExportManager::JOURNAL_METADATA_KEY]['@language'] ?? 'en',
                    'identifiers' => [
                        'permanent_item_number' => $this->getPaperid(),
                        'document_item_number' => $this->getDocid(),
                        'repository_identifier' => $this->getIdentifier(),
                        'concept_identifier' => $this->getConcept_identifier()
                    ],
                    'isTmp' => $this->isTmp(),
                    'flag' => $this->getFlag(),
                    'type' => $this->getType(),
                    'status' => [
                        'id' => $this->getStatus(),
                        'label' => [
                            'en' => $this->getStatusLabel('en'),
                            'fr' => $this->getStatusLabel(),
                        ]
                    ],
                    'url' => sprintf('%s/%s', $journal->getUrl(), $this->getDocid()),
                    'version' => $this->getVersion(),
                    'files' => $this->processFiles($journal->getUrl()),
                    'dates' => [
                        'first_submission_date' => $this->getSubmission_date(),
                        'posted_date' => $this->getWhen(),
                        'modification_date' => $this->getModification_date(),
                        'publication_date' => $this->getPublication_date()
                    ],
                    'volume' => $sVolume,
                    'secondary_volumes' => $this->getSecondaryVolumesToJson(),
                    'position_in_volume' => $this->getPosition(),
                    'section' => $sSection,
                    'journal' => [
                        'id' => $journal->getRvid(),
                        'code' => $journal->getCode(),
                        'name' => $journal->getName(),
                        'url' => $journal->getUrl(),
                    ],

                    'repository' => $this->getRepositoryToJson(),
                    'cited_by' => $citedBy,
                    'classifications' => $classifications,
                    'graphical_abstract_file' => $this->getGraphicalAbstractFileToJson(),
                    'graphical_abstract_alt' => $this->getStoredCurrentStringToJson('graphical_abstract_alt'),
                    'graphical_abstract_license' => $this->getStoredCurrentStringToJson('graphical_abstract_license'),
                    'metrics' => Episciences_Paper_Visits::getPaperMetricsByPaperId($this->getPaperid()),
                    'fundings' => $fundingReferences !== []
                        ? array_map(static fn(FundingReference $reference): array => $reference->toArray(), $fundingReferences)
                        : null,

                ],
                'latest_version_item_number' => (int)$this->getLatestVersionId(),
                'first_version_item_number' => $this->getPaperid(),
                'previous_versions' => $sPreviousVersions,
            ]

        ];
// Define the keys for better readability
        $keyBody = Episciences_Paper_XmlExportManager::BODY_KEY;
        $keyJournal = Episciences_Paper_XmlExportManager::JOURNAL_KEY;
        $keyJournalArticle = Episciences_Paper_XmlExportManager::JOURNAL_ARTICLE_KEY;
        $keyDatabase = Episciences_Paper_XmlExportManager::DATABASE_KEY;
        $keyConf = Episciences_Paper_XmlExportManager::CONFERENCE_KEY;
        $isConf = isset($xmlToArray[$keyBody][$keyConf]);
        $keyConfPaper = Episciences_Paper_XmlExportManager::CONFERENCE_PAPER_KEY;


        // Merge journal article or conference  data

        if (!$isConf) {

            if (!is_array($xmlToArray[$keyBody][$keyJournal][$keyJournalArticle])) {
                throw new InvalidArgumentException(sprintf("docid %s : %s-%s-%s is not an array", $this->getDocid(), $keyBody, $keyJournal, $keyJournalArticle));
            }


            $xmlToArray[$keyBody][$keyJournal][$keyJournalArticle] = array_merge(
                $xmlToArray[$keyBody][$keyJournal][$keyJournalArticle],
                $extraData[$keyJournalArticle]
            );

        } else {

            $xmlToArray[$keyBody][$keyConf][$keyConfPaper] = array_merge(
                $xmlToArray[$keyBody][$keyConf][$keyConfPaper],
                $extraData[$keyJournalArticle]
            );

        }

        $xmlToArray[$keyBody][$keyDatabase] = $extraData[$keyDatabase];


// Update document keys
        $document = $xmlToArray[$keyBody];
        $result = $serializer->serialize($document, 'json');
        $identifier = str_replace('"', '\"', $this->getIdentifier());
        $xmlToArray = null;
        return str_replace(array('"#"', '%%ID', '%%VERSION'), array('"value"', $identifier, $this->getVersion()), $result);
    }

    /**
     * Repository of the paper, exposed under database.current.repository. The "%%ID" and "%%VERSION" placeholders
     * of its URLs are replaced by toJson(). The identifier of a temporary version holds the names of its files, it
     * cannot be part of a URL: the document link is the one of the repository version, and there is no PDF link
     * (see database.current.files).
     * @return array<string, mixed>|null
     * @throws Zend_Db_Statement_Exception
     */
    private function getRepositoryToJson(): ?array
    {
        $repository = Episciences_Repositories::getRepositories()[$this->getRepoid()] ?? null;

        if ($repository === null) {
            return null;
        }

        // Not left to the replacement of the placeholders: the page of a paper may not follow the URL template
        $repository[Episciences_Repositories::REPO_DOCURL] = $this->getDocUrl();

        if ($this->isTmp()) {
            $repository[Episciences_Repositories::REPO_PAPERURL] = null;
        }

        return $repository;
    }

    /**
     * Build the public JSON representation of the paper's secondary volumes,
     * exposed under database.current.secondary_volumes.
     *
     * Returns null when the paper has no secondary volume, to stay consistent with
     * the other empty keys of database.current (volume, section, cited_by, ...).
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function getSecondaryVolumesToJson(): ?array
    {
        $primaryVid = (int)$this->getVid();
        $vids = [];

        foreach ($this->getOtherVolumes() as $volumePaper) {
            $vid = (int)$volumePaper->getVid();
            // a paper's primary volume is never one of its secondary volumes
            if ($vid > 0 && $vid !== $primaryVid) {
                $vids[$vid] = $vid;
            }
        }

        if ($vids === []) {
            return null;
        }

        $secondaryVolumes = [];

        foreach ($this->resolveSecondaryVolumes($vids) as $oVolume) {
            $secondaryVolumes[] = self::formatSecondaryVolumeToJson($oVolume);
        }

        return $secondaryVolumes !== [] ? $secondaryVolumes : null;
    }

    /**
     * Load the volumes behind a list of VIDs, with their settings.
     *
     * Two queries in total, instead of the three per volume that
     * Episciences_VolumesManager::find() would cost: toJson() runs on every Paper::save().
     *
     * @param int[] $vids
     * @return array<int, Episciences_Volume> keyed by VID, ordered by volume position
     */
    protected function resolveSecondaryVolumes(array $vids): array
    {
        $volumes = Episciences_VolumesManager::getList(['where' => 'VID IN (' . implode(',', $vids) . ')']);
        Episciences_VolumesManager::loadSettingsForVolumes($volumes);

        return $volumes;
    }

    /**
     * Public volume metadata exposed under database.current.secondary_volumes.
     * Private settings (access code, ...) are deliberately left out.
     *
     * @return array<string, mixed>
     */
    private static function formatSecondaryVolumeToJson(Episciences_Volume $oVolume): array
    {
        return [
            'id' => $oVolume->getVid() ?: null,
            'position' => $oVolume->getPosition(),
            'number' => $oVolume->getVol_num(),
            'year' => $oVolume->getVol_year(),
            'has_proceedings' => $oVolume->isProceeding() === 1,
            'titles' => $oVolume->getTitles(),
            'descriptions' => $oVolume->getDescriptions(),
            'bibliographical_references' => $oVolume->getBib_reference(),
        ];
    }

    /**
     * The paper's primary volume, loaded at most once per Paper instance.
     *
     * Exporting a paper reads the primary volume from several places in the same
     * pass — Paper::toJson(), Paper::getXml() and XmlExportManager::xmlExport() —
     * and Episciences_VolumesManager::find() costs three queries every time
     * (volume, settings, metadata). Memoising on the instance keeps the lifetime
     * tied to the paper rather than to the whole request, so a volume edited
     * elsewhere in the same request cannot be served from a stale cache.
     */
    public function getPrimaryVolume(): ?Episciences_Volume
    {
        if ($this->_primaryVolumeLoaded) {
            return $this->_primaryVolume;
        }

        $this->_primaryVolumeLoaded = true;

        $vid = (int)$this->getVid();

        if ($vid > 0) {
            $oVolume = Episciences_VolumesManager::find($vid);
            $this->_primaryVolume = $oVolume instanceof Episciences_Volume ? $oVolume : null;
        }

        return $this->_primaryVolume;
    }

    /**
     * Drops the memoised primary volume, so the next read reloads it.
     */
    public function resetPrimaryVolume(): self
    {
        $this->_primaryVolume = null;
        $this->_primaryVolumeLoaded = false;

        return $this;
    }

    /**
     * Filename of the paper's graphical abstract, carried over from the stored JSON.
     *
     * The graphical abstract keys (file, alt, license) are written straight into
     * PAPERS.DOCUMENT by GraphicalAbstractRepository, so toJson() has to read the
     * previous values back rather than rebuild them.
     *
     * Returns null, not an empty string, when the paper has no graphical abstract:
     * consistent with the other empty keys of database.current (volume, section,
     * cited_by, previous_versions).
     */
    private function getGraphicalAbstractFileToJson(): ?string
    {
        return $this->getStoredCurrentStringToJson('graphical_abstract_file');
    }

    /**
     * Trimmed string value of a database.current key of the stored JSON, null if absent or blank.
     */
    private function getStoredCurrentStringToJson(string $key): ?string
    {
        $current = $this->getDocument()[Episciences_Paper_XmlExportManager::DATABASE_KEY]['current'] ?? null;
        $value = is_array($current) && is_scalar($current[$key] ?? null) ? trim((string)$current[$key]) : '';

        return $value !== '' ? $value : null;
    }

    private function processTmpVersion(Episciences_Paper $paper): void
    {
        if (!$paper->isTmp()) {
            return;
        }

        $tmpIdentifier = $paper->getIdentifier();
        $tmpPaperId = (string)$paper->getPaperid();
        $subStr = substr($tmpIdentifier, (strlen($tmpPaperId) + 1));

        try {
            $tmpFiles = !Episciences_Tools::isJson($subStr) ? (array)$subStr : json_decode($subStr, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($tmpFiles)) {
                throw new InvalidArgumentException(sprintf('processTmpVersion() : $tmpFiles is not typed as an array for paperid %s', $tmpPaperId));
            }
            $tmpFiles = Episciences_Tools::arrayFilterEmptyValues($tmpFiles);
            $paper->tmpFiles = $tmpFiles;
        } catch (JsonException $e) {
            trigger_error($e->getMessage());
        }

    }

    /**
     * @param array $xmlToArray
     * @return array
     */
    private function processDatasetsToJson(array $xmlToArray): array
    {
        $docType = null;
        $programPath = null;
        $programKey = null;
        $renameFirstKey = true;

        // Determine the document type and set the program path
        if (isset($xmlToArray['body']['journal']['journal_article']['program'])) {
            $docType = 'journal';
            $programPath = &$xmlToArray['body']['journal']['journal_article']['program'];
        } elseif (isset($xmlToArray['body']['conference']['conference_paper']['program'])) {
            $docType = 'conference';
            $programPath = &$xmlToArray['body']['conference']['conference_paper']['program'];
        }

        // If a valid document type was found, process the program
        if ($docType !== null && is_array($programPath) && !empty($programPath)) {
            $items = [];


            // Collect all 'related_item' elements and $programKey from the program array
            foreach ($programPath as $programKey => $value) {

                if (($programKey === 'related_item')) {
                    $renameFirstKey = false;
                    $items[] = $value;

                } elseif (!empty($value['related_item'])) {
                    $items[] = $value['related_item'];
                }
            }

            // If there are related items, process them
            if (!empty($items)) {
                $result = self::addUnstructuredCitationToDatasetsToJson($this->getDatasets(), $items, 'markdown', $renameFirstKey);
                // Update the corresponding keys in $programPath with the processed result
                $programPath[$programKey] = $result;
            }
        }

        return $xmlToArray;
    }

    private static function addUnstructuredCitationToDatasetsToJson(array $datasets, array $relations, string $format = 'markdown', bool $renameFirstkey = true): array
    {
        // Create a map of _value => metatextCitation
        $citationMap = [];

        /** @var Episciences_Paper_Dataset $dataset */
        foreach ($datasets as $dataset) {
            $itemValue = Episciences_DoiTools::cleanDoi($dataset->getValue());
            $metatextCitation = $dataset->getMetatextCitation($format);

            if ($itemValue !== '' && $metatextCitation !== '') {
                $citationMap[$itemValue] = $metatextCitation;
            }
        }

        // Iterate over the second array to add 'unstructured_citation'
        foreach ($relations[0] as &$relation) {
            foreach ($relation as &$data) {
                if (isset($data['#'])) {
                    $citationKey = $data['#'];
                    if (!empty($citationMap[$citationKey])) {
                        $data['unstructured_citation'] = $citationMap[$citationKey];
                    }
                }
            }

            unset($data);
        }

        unset($relation);

        // Rename the key 0 to 'related_item'
        if (isset($relations[0]) && $renameFirstkey) {
            $relations['related_item'] = $relations[0];
            unset($relations[0]);
        }

        return $renameFirstkey ? $relations : $relations[0];
    }

    /**
     * @return mixed
     */
    public function getDatasets()
    {
        if (!$this->_datasets) {
            $this->loadDatasets();
        }
        return $this->_datasets;
    }

    /**
     * @param $datasets
     */
    public function setDatasets($datasets): void
    {
        $this->_datasets = $datasets;
    }

    private function loadDatasets(): void
    {
        if (!$this->_docId || !is_numeric($this->_docId)) {
            $this->_datasets = [];
            return;
        }
        $this->_datasets = Episciences_Paper_DatasetsManager::findByDocId($this->_docId);
    }

    /**
     * @param Episciences_Review|bool $journal
     * @return array|null
     * @throws Zend_Db_Statement_Exception
     */
    private function getPreviousVersionsToJson(Episciences_Review|bool $journal): ?array
    {
        $tmp = null;
        $sPreviousVersions = null;

        // Only the versions submitted from a repository: a temporary version has no repository identifier
        $aOPreviousVersions = $this->getPreviousVersions(false, false) ?? [];
        /** @var Episciences_Paper $oPaper */
        foreach ($aOPreviousVersions as $oPaper) {

            $tmp = [
                'identifiers' => [
                    'permanent_item_number' => $oPaper->getPaperid(),
                    'document_item_number' => $oPaper->getDocid(),
                    'repository_identifier' => $oPaper->getIdentifier(),
                    'concept_identifier' => $oPaper->getConcept_identifier()
                ],
                'version' => $oPaper->getVersion(),
                'dates' => [
                    'posted_date' => $oPaper->getWhen(),
                    'modification_date' => $oPaper->getModification_date(),
                ],
                'status' => [
                    'id' => $oPaper->getStatus(),
                    'label' => [
                        'en' => $oPaper->getStatusLabel('en'),
                        'fr' => $oPaper->getStatusLabel(),
                    ]
                ],

                'url' => sprintf('%s/%s', $journal->getUrl(), $oPaper->getDocid()),
            ];

            $sPreviousVersions[] = $tmp;

        }

        unset($tmp);
        return $sPreviousVersions;
    }

    /**
     * return an array of papers (previous versions of this paper)
     * @param bool $isCurrentVersionIncluded
     * @param bool $includeTempVersions
     * @return array|null
     * @throws Zend_Db_Statement_Exception
     */
    public function getPreviousVersions(bool $isCurrentVersionIncluded = false, bool $includeTempVersions = true): ?array
    {
        if ($this->getPaperid() === $this->getDocid()) {
            return null;
        }

        $filter = (int)$includeTempVersions;

        // The list with the current version is never kept: it is not the list of the previous versions
        if (!$isCurrentVersionIncluded && isset($this->_previousVersions[$filter])) {
            return $this->_previousVersions[$filter];
        }

        $papers = $this->fetchVersions($isCurrentVersionIncluded, $includeTempVersions);

        if (empty($papers)) {
            return null;
        }

        if (!$isCurrentVersionIncluded) {
            $this->_previousVersions[$filter] = $papers;
        }

        return $papers;
    }

    /**
     * @return array<int, Episciences_Paper> versions of this paper by docid, up to this one, latest first
     * @throws Zend_Db_Statement_Exception
     */
    private function fetchVersions(bool $isCurrentVersionIncluded, bool $includeTempVersions): array
    {
        if (!$this->getPaperid()) {
            return [];
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()
            ->from(T_PAPERS)
            ->where('PAPERID = ?', $this->getPaperid())
            ->where($isCurrentVersionIncluded ? '`WHEN` <= ?' : '`WHEN` < ?', $this->getWhen())
            ->order('WHEN DESC');

        if (!$includeTempVersions) {
            $sql->where('REPOID != 0');
        }

        return array_map(static fn(array $row): Episciences_Paper => new Episciences_Paper($row), $db->fetchAssoc($sql));
    }

    /**
     * @return string | null
     */
    public function getConcept_identifier(): ?string
    {
        return $this->_concept_identifier;
    }

    /**
     * @param string|null $conceptIdentifier
     * @return $this
     */
    public function setConcept_identifier(string $conceptIdentifier = null): self
    {
        if (
            $conceptIdentifier &&
            !$this->hasConceptIdentifier() &&
            !$this->isTmp() // repoId = 0 : no repository, hence no concept identifier
        ) {
            throw new \InvalidArgumentException('Concept identifier should be applied exclusively to submissions coming from a repository exposing concept identifiers');
        }

        $this->_concept_identifier = $conceptIdentifier;
        return $this;
    }

    /**
     * @return mixed
     */
    public function getModification_date()
    {
        return $this->_modification_date;
    }

    /**
     * @param $modification_date
     * @return $this
     */
    public function setModification_date($modification_date): self
    {
        $this->_modification_date = $modification_date;
        return $this;
    }

    public function getStatusLabel(string $lang = null): string
    {

        $label = Episciences_PapersManager::getStatusLabel($this->getStatus());

        if ($lang) {

            try {
                $translator = Zend_Registry::get('Zend_Translate');
                $label = $translator->translate($label, $lang);
            } catch (Zend_Exception $e) {
                trigger_error($e->getMessage());
            }
        }

        return $label;
    }

    /**
     * get paper position in volume
     * @return int | null
     */
    public function getPosition()
    {
        /** @var $volumePaperPosition [PAPERID => POSITION] */

        if (null === $this->_position && !empty($this->_vId)) {
            $volumePaperPosition = Episciences_VolumesManager::loadPositionsInVolume($this->_vId);
            return array_key_exists($this->_paperId, $volumePaperPosition) ? (int)$volumePaperPosition[$this->getPaperid()] : null;
        }

        return $this->_position;
    }

    /**
     * set paper position in volume
     * @param int|null $position
     * @return $this
     */
    public function setPosition(int $position = null): self
    {

        $this->_position = $position;

        return $this;

    }

    /**
     * @param $key
     * @return mixed|null
     */
    public function getSetting($key)
    {
        $settings = $this->getSettings();
        if (is_array($settings) && array_key_exists($key, $settings)) {
            return $settings[$key];
        }

        return null;
    }

    /**
     * @return mixed
     */
    public function getSettings()
    {
        if (!$this->_settings) {
            $this->loadSettings();
        }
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
     * @return bool
     */
    public function loadSettings(): bool
    {
        if (!$this->getDocid() || !is_numeric($this->getDocid())) {
            return false;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->from(T_PAPER_SETTINGS, ['SETTING', 'VALUE'])->where('DOCID = ?', $this->getDocid());
        $this->setSettings($db->fetchPairs($sql));
        return true;
    }

    /**
     * @return array|null
     */
    public function getDocument(): ?array
    {
        return $this->_document;
    }

    /**
     * @param string|null $document
     * @return Episciences_Paper
     */
    public function setDocument(string $document = null): self
    {

        if ($document) {

            try {
                $document = json_decode($document, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                trigger_error($e->getMessage());
                $document = null;
            }
        }

        $this->_document = $document;
        return $this;
    }

    /**
     * fetch a metadata
     * @param $name string metadata name
     * @param null $key array index (if metadata is an array)
     * @return mixed|null
     */
    public function getMetadata($name, $key = null)
    {
        if (!$this->_metadata && $this->getRecord()) {
            $this->setMetadata($this->getRecord());
        }

        $result = null;
        $metadata = $this->_metadata;

        // if metadata exists
        if (is_array($metadata) && array_key_exists($name, $metadata)) {

            $currentMeta = $metadata[$name];

            if ($name === 'subjects' || $name === 'title_translations') {
                $processedResult = [];
                foreach ($currentMeta as $index => $value) {
                    if (is_array($value)) {
                        $this->processArrayValueByLanguage($value, $processedResult);
                    } else {
                        $this->processSingleValueByLanguage($index, $value, $processedResult);
                    }
                }

                $currentMeta = $processedResult;

            }

            if ($key) {
                if (array_key_exists($key, $currentMeta)) {
                    $result = $currentMeta[$key];
                }
            } else {
                $result = $currentMeta;
            }
        }
        if (is_array($result)) {
            $result = array_map('Episciences_Tools::spaceCleaner', $result);
            $result = array_map('Episciences_Tools::decodeAmpersand', $result);
        } else {
            $result = Episciences_Tools::spaceCleaner($result);
            // On reçois des chaînes avec des entités HTML (&amp;)
            // Pour revenir au texte logique (un seul &).
            $result = Episciences_Tools::decodeAmpersand($result);
        }
        return $result;

    }

    /**
     * @param string $xml
     * @return $this
     */
    public function setMetadata(string $xml): self
    {
        $metadata = [];

        $metadata['id'] = $this->getDocid();

        try {
            $metadata['submitter'] = Episciences_Tools::xpath($xml, '/episciences/submitter');
            $metadata['submission_date'] = Episciences_Tools::xpath($xml, '/episciences/submission_date');
            $metadata['publication_date'] = Episciences_Tools::xpath($xml, '/episciences/publication_date');
            $metadata['version'] = Episciences_Tools::xpath($xml, '/episciences/version');
            $metadata['title'] = Episciences_Tools::xpath($xml, '//dc:title', true);
            // unlike 'title', keeps every <dc:title> node, including duplicate xml:lang values (e.g. short/long title in the same language)
            $metadata['title_translations'] = Episciences_Tools::xpath($xml, '//dc:title', true, false);
            $metadata['description'] = Episciences_Tools::xpath($xml, '//dc:description', true);
            $metadata['authors'] = Episciences_Tools::xpath($xml, '//dc:creator', true);
            $metadata['subjects'] = Episciences_Tools::xpath($xml, '//dc:subject', true, false);
            $metadata['language'] = Episciences_Tools::xpath($xml, '//dc:language');
            $metadata['type'] = Episciences_Tools::xpath($xml, '//dc:type');
            $metadata['licenses'] = Episciences_Tools::xpath($xml, '//dc:rights');
        } catch (Exception $e) {
            $metadata['title'] = 'Erreur : la source XML de ce document semble corrompue. Les métadonnées ne sont pas utilisables.';
            $metadata['description'] = 'Merci de contacter le support pour vérifier le document et ses métadonnées';
        }

        $hookResult = Episciences_Repositories::callHook('hookFilterMetadata', [
            'repoId'   => $this->getRepoid(),
            'metadata' => $metadata,
            'xml'      => $xml
        ]);
        if (isset($hookResult['metadata']) && is_array($hookResult['metadata'])) {
            $metadata = $hookResult['metadata'];
        }

        $this->_metadata = $metadata;
        return $this;
    }

    private function processArrayValueByLanguage($valueCollection, &$result = []): void
    {
        foreach ($valueCollection as $languageCode => $value) {
            $value = trim($value);
            $isStringKey = is_string($languageCode);
            try {
                $languageCode = ($isStringKey && $translatedKey = Languages::getAlpha2Code($languageCode)) ? $translatedKey : $languageCode;
            } catch (MissingResourceException $missingResourceException) {
                // $languageCode remains $languageCode
            }

            if ($isStringKey) {
                $result[$languageCode][] = $value;
            } else {
                $result[] = $value;
            }
        }
    }

    private function processSingleValueByLanguage($languageCode, $value, &$result = []): void
    {
        $isStringIndex = is_string($languageCode);
        $value = trim($value);
        try {
            $languageCode = ($isStringIndex && $translatedIndex = Languages::getAlpha2Code($languageCode)) ? $translatedIndex : $languageCode;
        } catch (MissingResourceException $missingResourceException) {
            // $index remains $index
        }

        if ($isStringIndex) {
            $result[$languageCode][] = $value;
        } else {
            $result[] = $value;
        }
    }

    /**
     * @return string
     */
    public function getFlag(): string
    {
        return $this->_flag;
    }

    /**
     * @param string $flag
     * @return $this
     */
    public function setFlag(string $flag): \Episciences_Paper
    {
        $this->_flag = $flag;
        return $this;
    }

    private function processFiles(string $journalUrl): array
    {

        $processedFile = [];

        if ($this->hasFilesEnrichment()) {
            $oCurrentFiles = $this->getFiles();
            /** @var Episciences_Paper_File $oCFile */
            foreach ($oCurrentFiles as $oCFile) {

                $fTmp = [
                    'name' => $oCFile->getName(),
                    'size' => $oCFile->getFileSize(),
                    'link' => $oCFile->getDownloadLike()
                ];

                $processedFile[] = $fTmp;

            }

        } elseif ($this->isTmp()) {

            if (isset($this->tmpFiles)) {

                foreach ($this->tmpFiles as $fileName) {

                    $fTmp = [
                        'name' => $fileName,
                        'link' => $journalUrl . Episciences_Tools::buildTmpFileUrl((int)$this->getPaperid(), (string)$fileName)
                    ];

                    $processedFile[] = $fTmp;
                }
            }

        } else {

            $processedFile = [
                'link' => !$this->isPublished() ? $this->getPaperUrl() : sprintf('%s/%s/pdf', $journalUrl, $this->getDocid())
            ];

        }

        return $processedFile;
    }

    /**
     * @return mixed
     */
    public function getFiles()
    {
        if (!$this->_files) {
            $this->loadFiles();
        }

        return $this->_files;
    }

    /**
     * @param mixed $files
     */
    public function setFiles($files): void
    {
        $this->_files = $files;
    }

    private function loadFiles(): void
    {
        if (!$this->_docId || !is_numeric($this->_docId)) {
            $this->_files = [];
            return;
        }

        $this->_files = Episciences_Paper_FilesManager::findByDocId($this->_docId);
    }

    /**
     * Return Repository URL of a paper
     * @return mixed
     */
    public function getPaperUrl()
    {
        if (!$this->_paperUrl) {
            $this->setPaperUrl(Episciences_Repositories::getPaperUrl($this->getRepoid(), $this->getIdentifier(), $this->getVersion()));
        }

        return $this->_paperUrl;
    }

    /**
     * @param $url
     * @return $this
     */
    public function setPaperUrl($url): self
    {
        $this->_paperUrl = $url;
        return $this;
    }

    /**
     * @return mixed
     */
    public function getSubmission_date()
    {
        return $this->_submission_date;
    }

    /**
     * @param $submission_date
     * @return $this
     */
    public function setSubmission_date($submission_date = null): self
    {
        $this->_submission_date = $submission_date ?: new Zend_Db_Expr('NOW()');
        return $this;
    }

    /**
     * @return mixed
     */
    public function getPublication_date()
    {
        return $this->_publication_date;
    }

    /**
     * @param $publication_date
     * @return $this
     */
    public function setPublication_date($publication_date): self
    {
        $this->_publication_date = $publication_date;
        return $this;
    }

    /**
     * @return string|false|null
     */
    public function getLatestVersionId(): string|false|null
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()
            ->from(T_PAPERS, 'DOCID')
            ->where('PAPERID = ?', $this->getPaperid())
            ->order('WHEN DESC');
        $latestId = $db->fetchOne($sql);
        $this->_latestVersionId = $latestId;
        return $latestId;
    }

    /**
     * @return string | null
     */
    public function getPassword(): ?string
    {
        return $this->_password;
    }

    /**
     * @param string|null $paperPassword
     * @param bool $encrypt
     * @return $this
     */
    public function setPassword(string $paperPassword = null, bool $encrypt = false): self
    {

        if (!empty($paperPassword) && $encrypt) {

            try {

                $paperPassword = $this->encryptPassword($paperPassword);

            } catch (Exception $e) {
                trigger_error($e->getMessage(), E_USER_WARNING);
                // never store the clear-text value; keep the previously stored (encrypted) one
                return $this;

            }
        }

        $this->_password = $paperPassword;

        return $this;
    }

    /**
     * @throws Exception when the journal crypto key is missing or unusable
     */
    protected function encryptPassword(string $plainPassword): string
    {
        return Episciences_Tools::encrypt($plainPassword);
    }

    /**
     * Create or delete a position in volume
     * @return int|null
     */
    public function applyPositioningStrategy(): ?int
    {

        if (empty($this->getVid())) {
            return null;
        }

        if (in_array($this->getStatus(), self::DO_NOT_SORT_THIS_KIND_OF_PAPERS, true)) {
            $this->deletePosition();
            $this->setPosition();
            return null;
        }

        return $this->createPositionProcessing();

    }

    /**
     *delete paper volume position
     * @return int
     */
    public function deletePosition()
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $where['VID = ?'] = $this->getVid();
        $where['PAPERID = ?'] = $this->getPaperid();

        return ($db->delete(T_VOLUME_PAPER_POSITION, $where) > 0);
    }

    /**
     * @return int|null
     */
    private function createPositionProcessing()
    {
        return $this->getPosition() ?? $this->insertPosition();
    }

    /**
     * assign position
     * @return int|null
     */
    private function insertPosition(): ?int
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $select = $this->nextPositionQuery();
        $position = $db->fetchOne($select);

        if (!is_numeric($position)) {
            return null;
        }

        $paperPosition[$position] = $this->getPaperid();

        Episciences_VolumesManager::savePaperPositionsInVolume($this->getVid(), $paperPosition);

        return $this->setPosition((int)$position)->getPosition();
    }

    /**
     * retourne la prochaine position
     * @return Zend_Db_Select
     */
    private function nextPositionQuery(): \Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        return $db->select()
            ->from(T_VOLUME_PAPER_POSITION, new Zend_Db_Expr('MAX(POSITION) + 1 AS POSITION'))
            ->where('VID = ?', $this->getVid());
    }

    /**
     * fetch average rating (calculated from all completed rating reports)
     * @param int $precision
     * @return bool|float|null
     * @throws Zend_Db_Statement_Exception
     */
    public function getAverageRating(int $precision = 0)
    {
        $ratings = $this->getRatings();
        if (empty($ratings)) {
            return false;
        }
        return Episciences_Rating_Manager::getAverageRating($ratings, $precision);
    }

    /**
     * return paper rating reports (can be filtered)
     * @param null $reviewer_uid : if reviewer_uid is given, filter reports that were not emitted by this reviewer
     * @param null $status : if status is given, filter reports that do not match
     * @param Episciences_User|null $user : if user is given, remove criteria that this user is not allowed to see
     * @return Episciences_Rating_Report[]
     * @throws Zend_Db_Statement_Exception
     */
    public function getRatings($reviewer_uid = null, $status = null, Episciences_User $user = null)
    {
        $reports = $this->_ratings;

        // if a reviewer uid is provided, remove rating reports that do not match
        if ($reviewer_uid && $reports) {
            $reports = $this->filterReportsByReviewer($reports, $reviewer_uid);
        }

        // if a status is provided, remove rating reports that do not match
        if ($status && $reports) {
            $reports = $this->filterReportsByStatus($reports, $status);
        }

        // if visibility filter is activated, remove criteria that not authenticated/authenticated user is not allowed to see
        if ((!Episciences_Auth::isLogged() || $user) && $reports) {
            $reports = $this->filterReportsByUserRole($reports, $user);
        }

        return $reports;
    }

    /**
     * @param $ratings
     * @return $this
     */
    public function setRatings($ratings): self
    {
        $this->_ratings = $ratings;
        return $this;
    }

    /**
     * filter an array of rating reports, according to a reviewer uid
     * @param Episciences_Rating_Report[] $reports
     * @param $uid
     * @return Episciences_Rating_Report[]
     */
    public function filterReportsByReviewer(array $reports, $uid): array
    {
        /** @var Episciences_Rating_Report $report */
        foreach ($reports as $id => $report) {
            if ($report->getUid() != $uid) {
                unset($reports[$id]);
            }
        }
        return $reports;
    }

    /**
     * filter an array of rating reports, according to a rating status
     * @param Episciences_Rating_Report[] $reports
     * @param $status
     * @return Episciences_Rating_Report[]
     */
    public function filterReportsByStatus(array $reports, $status): array
    {
        /** @var Episciences_Rating_Report $report */
        foreach ($reports as $id => $report) {
            if ($report->getStatus() != $status) {
                unset($reports[$id]);
            }
        }
        return $reports;
    }

    /**
     * filter an array of rating reports criterion, according to a given user
     * @param Episciences_Rating_Report[] $reports
     * @param Episciences_User $user
     * @return Episciences_Rating_Report[]
     * @throws Zend_Db_Statement_Exception
     */
    public function filterReportsByUserRole(array $reports, Episciences_User $user = null): array
    {
        if (null != $user) {
            $review = Episciences_ReviewsManager::find(RVID);
            $review->loadSettings();

            if ($user->getUid() == $this->getUid()) {
                // user is the paper contributor
                $visibility = [
                    Episciences_Rating_Criterion::VISIBILITY_PUBLIC,
                    Episciences_Rating_Criterion::VISIBILITY_CONTRIBUTOR
                ];
            } elseif (
                (
                    Episciences_Auth::isChiefEditor() ||
                    Episciences_Auth::isSecretary() ||
                    // last, as it may query the assignments
                    $this->isEditorForReportVisibility(
                        $user,
                        $review->getSetting(Episciences_Review::SETTING_ENCAPSULATE_EDITORS) == 1
                    )
                ) &&
                !$this->isCoAuthorOfAnyVersion()
            ) {
                // user is an editor, and not a co-author of the paper
                $visibility = [
                    Episciences_Rating_Criterion::VISIBILITY_PUBLIC,
                    Episciences_Rating_Criterion::VISIBILITY_CONTRIBUTOR,
                    Episciences_Rating_Criterion::VISIBILITY_EDITORS
                ];
            } else {
                // user has no specific privilege
                $visibility = [Episciences_Rating_Criterion::VISIBILITY_PUBLIC];
            }

        } else { // not logged
            $visibility = [Episciences_Rating_Criterion::VISIBILITY_PUBLIC];
        }

        return $this->filterRatingReports($reports, $visibility, $user);
    }

    /**
     * Check if a user sees the rating criteria reserved to editors.
     * The assigned editor (or guest editor) always does, including the one assigned to the latest version
     * when this paper is a previous version (same rule as the report details, see isAssignedEditor()).
     * Without editors encapsulation, any editor does too.
     *
     * @param Episciences_User $user
     * @param bool $isEditorsEncapsulated
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    protected function isEditorForReportVisibility(Episciences_User $user, bool $isEditorsEncapsulated): bool
    {
        return (!$isEditorsEncapsulated && $user->isEditor()) || $this->isAssignedEditor((int)$user->getUid());
    }

    /**
     * fetch an editor
     * @param $uid
     * @return Episciences_Editor|bool
     * @throws Zend_Db_Statement_Exception
     */
    public function getEditor($uid)
    {
        if (empty($this->_editors)) {
            $editors = Episciences_PapersManager::getEditors($this->getDocid(), true, true);
            $this->_editors = is_array($editors) ? $editors : [];
        }

        return array_key_exists($uid, $this->_editors) ? $this->_editors[$uid] : false;
    }

    /**
     * fetch editors
     * @param bool $active
     * @param bool $getCASdata
     * @return array
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     */
    public function getEditors($active = true, $getCASdata = false): array
    {
        if (empty($this->_editors) || $getCASdata) {
            $editors = Episciences_PapersManager::getEditors($this->getDocid(), $active, $getCASdata);
            $this->_editors = is_array($editors) ? $editors : [];
        }

        return $this->_editors;
    }

    /**
     * @param int|null $uid
     * @return bool
     */
    public function isEditor(int $uid = null): bool
    {

        if (!$uid) {
            return false;
        }

        try {

            $editor = $this->getEditor($uid);

        } catch (Zend_Db_Statement_Exception $e) {
            trigger_error($e->getMessage());
        }

        return !empty($editor);

    }

    /**
     * filter rating reports
     * @param array $reports
     * @param array $visibility
     * @param Episciences_User|null $user
     * @return array
     */
    private function filterRatingReports(array $reports, array $visibility = [Episciences_Rating_Criterion::VISIBILITY_PUBLIC], Episciences_User $user = null): array
    {
        /** @var Episciences_Rating_Report $report */
        foreach ($reports as &$report) {
            $report = clone $report;
            /** @var Episciences_Rating_Criterion $criterion */
            foreach ((array)$report->getCriteria() as $criterion) {
                if ($criterion->isEmpty()) { // git #248 : ne pas afficher les rapport vides
                    $report->removeCriterion($criterion->getId());
                } elseif (!in_array($criterion->getVisibility(), $visibility)) {
                    if (null != $user && $report->getUid() == $user->getUid()) {
                        continue;
                    }
                    $report->removeCriterion($criterion->getId());
                }
            }

            if (empty($report->getCriteria())) {
                unset($reports[$report->getUid()]);
            }
        }
        return $reports;
    }

    /**
     * assign user to paper (reviewer or editor)
     * @param $uid
     * @param $roleId
     * @param null $status
     * @return bool|int
     * @throws Zend_Exception
     */
    public function assign($uid, $roleId, $status = null)
    {
        if (!is_numeric($uid)) {
            return false;
        }

        $oAssignment = new Episciences_User_Assignment([
            'uid' => $uid,
            'item' => Episciences_User_Assignment::ITEM_PAPER,
            'itemid' => $this->getDocid(),
            'roleid' => $roleId,
            'status' => Ccsd_Tools::ifsetor($status, Episciences_User_Assignment::STATUS_ACTIVE)
        ]);

        $oAssignment->setRvid($this->getRvid());

        if ($oAssignment->save()) {
            return $oAssignment->getId();
        }

        throw new Zend_Exception("Failed to save assignment.");

    }

    /**
     * remove user assignment (reviewer or editor)
     * @param $uid
     * @param $roleId
     * @return bool|int
     * @throws Zend_Exception
     */
    public function unassign($uid, $roleId)
    {
        if (!is_numeric($uid)) {
            return false;
        }

        $oAssignment = new Episciences_User_Assignment([
            'uid' => $uid,
            'item' => Episciences_User_Assignment::ITEM_PAPER,
            'itemid' => $this->getDocid(),
            'roleid' => $roleId,
            'status' => Ccsd_Tools::ifsetor($status, Episciences_User_Assignment::STATUS_INACTIVE)
        ]);

        $oAssignment->setRvid($this->getRvid());

        if ($oAssignment->save()) {
            return $oAssignment->getId();
        }

        throw new Zend_Exception("Failed to save assignment.");

    }

    /**
     * Return the DOCID of an existing non-deleted paper that matches this
     * paper's identifier (or concept identifier) and optional version/journal,
     * or 0 when no match is found.
     *
     * When $strict is true the search is scoped to the current journal (RVID).
     * When several versions exist the most recent one is returned.
     *
     * @param bool $strict Restrict the lookup to the current journal.
     * @return int DOCID of the matching paper, or 0 if none exists.
     */
    public function findExistingDocId(bool $strict = true): int
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $sql = $db->select()->from(T_PAPERS, ['DOCID']);

        if ($strict) {
            $sql->where('RVID = ?', $this->getRvid());
        }

        $sql->where('STATUS != ?', self::STATUS_DELETED);

        if ($this->getConcept_identifier()) { // Concept identifier to be used only for repositories with hook
            $sql->where('CONCEPT_IDENTIFIER = ?', $this->getConcept_identifier());
        } else {
            $sql->where('IDENTIFIER = ?', $this->getIdentifier());
        }

        if ($this->getVersion()) {
            $sql->where('VERSION = ?', $this->getVersion());
        }
        // If there are several versions of the article, we retrieve the latest version of the article
        // (the docid breaks the tie between rows saved at the same second)
        $sql->order('WHEN DESC')->order('DOCID DESC');

        return (int)($db->fetchOne($sql));
    }

    /**
     * Return true when a non-deleted paper matching this paper's identifier
     * (or concept identifier) already exists in the database.
     *
     * @param bool $strict Restrict the lookup to the current journal (RVID).
     * @return bool
     */
    public function alreadyExists(bool $strict = true): bool
    {
        return $this->findExistingDocId($strict) !== 0;
    }

    /**
     * check if paper can be reviewed
     * paper can be reviewed if status is not one of these:
     * accepted, published, refused, removed, deleted, obsolete
     * @return bool
     */
    public function canBeReviewed(): bool
    {
        return
            (
                $this->isEditable() &&
                !$this->isAccepted() &&
                !$this->isRevisionRequested() &&
                !$this->isCopyEditingProcessStarted() &&
                !$this->isReadyToPublish()
            );
    }

    /**
     * check if paper can be edited
     * paper is editable if status is not one of these:
     * published, refused, removed, deleted, obsolete
     * @return bool
     */
    public function isEditable(): bool
    {
        return (Episciences_Auth::getUid() !== $this->getUid()) &&
            !in_array($this->getStatus(), self::$_noEditableStatus, true);
    }

    /**
     * @return bool
     */
    public function isAccepted(): bool
    {
        return ($this->getStatus() === self::STATUS_ACCEPTED);
    }

    public function isRevisionRequested(): bool
    {
        return in_array($this->getStatus(), self::STATUS_WITH_EXPECTED_REVISION, true);
    }

    /**
     * @return bool
     */

    public function isCopyEditingProcessStarted(): bool
    {
        return in_array($this->getStatus(), [
            self::STATUS_CE_WAITING_FOR_AUTHOR_SOURCES,
            self::STATUS_CE_WAITING_AUTHOR_FINAL_VERSION,
            self::STATUS_CE_AUTHOR_SOURCES_DEPOSED,
            self::STATUS_CE_AUTHOR_FINAL_VERSION_DEPOSED,
            self::STATUS_CE_REVIEW_FORMATTING_DEPOSED,
            self::STATUS_CE_AUTHOR_FORMATTING_DEPOSED,
            self::STATUS_ACCEPTED_FINAL_VERSION_SUBMITTED_WAITING_FOR_COPY_EDITORS_FORMATTING,
            self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION
        ], true);
    }

    public function isReadyToPublish(): bool
    {
        return in_array($this->getStatus(),
            [self::STATUS_CE_READY_TO_PUBLISH, self::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION],
            true);
    }

    /**
     * @return bool
     */
    public function isApprovedByAuthor(): bool
    {
        return ($this->getStatus() === self::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION);
    }

    /**
     * @return bool
     */
    public function isTmpVersionAccepted(): bool
    {
        return ($this->getStatus() === self::STATUS_TMP_VERSION_ACCEPTED);
    }

    /**
     * @return bool
     */
    public function isRefused(): bool
    {
        return ($this->getStatus() === self::STATUS_REFUSED);
    }

    /**
     * @return bool
     */
    public function isRemoved(): bool
    {
        return ($this->getStatus() === self::STATUS_REMOVED);
    }

    /**
     * @return bool
     */
    public function isDeleted(): bool
    {
        return ($this->getStatus() === self::STATUS_DELETED);
    }

    /**
     * Verifie si le processus de publication d'un article a été abandonné
     * @return bool
     */
    public function isAbandoned(): bool
    {
        return ($this->getStatus() === self::STATUS_ABANDONED);
    }

    /**
     * @param $uid
     * @return mixed|null
     */
    public function getRating($uid)
    {
        $ratings = $this->_ratings;
        return (is_array($ratings) && array_key_exists($uid, $ratings)) ? $ratings[$uid] : null;
    }

    /**
     * @param $uid
     * @return mixed|null
     */
    public function getReport($uid)
    {
        $reports = $this->_reports;
        return (is_array($reports) && array_key_exists($uid, $reports)) ? $reports[$uid] : null;
    }

    /**
     * @return mixed
     */
    public function getHistory()
    {
        if (!$this->_history) {
            $this->loadHistory();
        }
        return $this->_history;
    }

    /**
     * @param $history
     * @return $this
     */
    public function setHistory($history): self
    {
        $this->_history = $history;
        return $this;
    }

    /**
     * Load history
     * @return $this
     */
    public function loadHistory(): self
    {
        $history = null;

        if ($this->getPaperid()) {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();

            $sql = $this->loadHistoryQuery()
                ->order('DOCID DESC')
                ->order('DATE DESC')
                ->order('LOGID DESC');

            $logs = $db->fetchAll($sql);

            $versionsIds = $this->getVersionsIds();
            $versionsNumbers = array_flip($versionsIds);

            // sort logs by version (docid)
            foreach ($logs as $log) {
                $history[$versionsNumbers[$log['DOCID']]]['logs'][] = $log;
                if (!array_key_exists('docid', $history[$versionsNumbers[$log['DOCID']]])) {
                    $history[$versionsNumbers[$log['DOCID']]]['docid'] = $log['DOCID'];
                }
            }
        }

        return $this->setHistory($history);
    }

    /**
     * Load history query
     * @param string|array $cols
     * @return Zend_Db_Select
     */
    private function loadHistoryQuery(string|array $cols = '*'): Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        return $db?->select()
            ->from(T_LOGS, $cols)
            ->where('PAPERID = ?', $this->getPaperid());
    }

    /**
     * @param int|array $statues
     * @param string|array $cols
     * @return Zend_Db_Select
     */

    private function loadHistoryByStatuesQuery(int|array $statues, string|array $cols = '*'): Zend_Db_Select
    {
        $query = $this->loadHistoryQuery($cols);

        if (is_int($statues)) {
            $query->where('status = ?', $statues);
        } else {
            $query->where('status in (?)', $statues);
        }

        //in some situations, an article may be accepted several times:
        // the objective is to know when the article was first accepted
        $query->order('DOCID ASC')
            ->order('DATE ASC')
            ->order('LOGID ASC');

        return $query;
    }

    /**
     * @return mixed
     */
    public function getVersionsIds()
    {
        if (!$this->_versionsIds) {
            $this->loadVersionsIds();
        }
        return $this->_versionsIds;
    }

    /**
     * @param $versionsIds
     * @return $this
     */
    public function setVersionsIds($versionsIds): self
    {
        $this->_versionsIds = $versionsIds;
        return $this;
    }

    /**
     * load other versions ids
     * @return $this
     */
    public function loadVersionsIds(): self
    {
        $versionsIds = [];
        if ($this->getPaperid()) {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $sql = $db->select()
                ->distinct()
                ->from(T_PAPERS, ['DOCID', 'VERSION', 'WHEN'])
                ->where('PAPERID = ?', $this->getPaperid())
                ->order('WHEN ASC');

            $sqlResult = $db->fetchAssoc($sql);

            foreach ($sqlResult as $docId => $value) {
                $version = (string)$value['VERSION'];
                $versionsIds[$version] = $docId;
            }
        }

        return $this->setVersionsIds($versionsIds);
    }

    /**
     * return episciences version number when given a docid (default: current docid)
     * @param null $docId
     * @return null
     */
    public function getVersionNumber($docId = null)
    {
        $version = null;

        if (!$docId) {
            $docId = $this->getDocid();
        }

        $versionsIds = $this->getVersionsIds();
        if (is_array($versionsIds)) {
            $versions = array_flip($versionsIds);
            if (array_key_exists($docId, $versions)) {
                $version = $versions[$docId];
            }
        }

        return $version;
    }

    /**
     * fetch suggested reviewers
     * @return mixed
     */
    public function getSuggestedReviewers()
    {
        if (empty($this->_suggestedReviewers)) {

            $suggestedReviewers = Episciences_ReviewersManager::getSuggestedReviewers($this->getDocid());
            $this->setSuggestedReviewers($suggestedReviewers);
        }

        return $this->_suggestedReviewers;
    }

    /**
     * @param $reviewers
     * @return $this
     */
    public function setSuggestedReviewers($reviewers): self
    {
        $this->_suggestedReviewers = $reviewers;
        return $this;
    }

    /**
     * fetch suggested editors
     * @return array
     */
    public function getSuggestedEditors(): array
    {
        if (empty($this->_suggestedEditors)) {

            $suggestedEditors = Episciences_EditorsManager::getSuggestedEditors($this->getDocid());
            $this->_suggestedEditors = $suggestedEditors;
        }

        return $this->_suggestedEditors;
    }

    /**
     * fetch comments
     * @param array $settings
     * @return array|null
     */
    public function getComments(array $settings = [])
    {
        if (empty($this->_comments)) {
            $this->_comments = Episciences_CommentsManager::getList($this->getDocid(), $settings);
        }

        return $this->_comments;
    }

    /**
     * @param $grid
     * @return $this
     */
    public function setRatingGrid($grid): self
    {
        $this->_ratingGrid = $grid;
        return $this;
    }

    /**
     * @param null $status
     * @param bool $priority
     * @return int|null
     * @throws Zend_Db_Statement_Exception
     */
    public function updateStatus($status = null, $priority = false)
    {
        $currentStatus = $this->getStatus();
        $newStatus = null;

        // process status priority
        if (!$priority) {

            // Ancien statut : demande de modifications
            if ($currentStatus === self::STATUS_WAITING_FOR_MINOR_REVISION || $currentStatus === self::STATUS_WAITING_FOR_MAJOR_REVISION) {

                // Nouveau statut : l'auteur répond sans modifications
                if ($status === self::STATUS_NO_REVISION) {
                    if ($this->isReviewed()) {
                        $newStatus = self::STATUS_REVIEWED;
                    } elseif ($this->isBeingReviewed()) {
                        $newStatus = self::STATUS_BEING_REVIEWED;
                    } elseif (count($this->getReviewers())) {
                        $newStatus = self::STATUS_OK_FOR_REVIEWING;
                    } else {
                        $newStatus = self::STATUS_SUBMITTED;
                    }
                }

            } elseif ($currentStatus === self::STATUS_WAITING_FOR_COMMENTS) {

                if ($this->isReviewed()) {
                    $newStatus = self::STATUS_REVIEWED;
                } elseif ($this->isBeingReviewed()) {
                    $newStatus = self::STATUS_BEING_REVIEWED;
                } elseif (count($this->getReviewers())) {
                    $newStatus = self::STATUS_OK_FOR_REVIEWING;
                } else {
                    $newStatus = self::STATUS_SUBMITTED;
                }

            }

            $status = ($newStatus) ?: $status;

        }

        $this->setStatus($status);

        // TODO : vérifier mise à jour du statut XML (sans réécrire le XML à chaque récupération de l'article..)

        return $status;
    }

    /**
     * check if all reviewers have completed their report
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function isReviewed(): bool
    {

        $reports = $this->getReports();

        if (!$reports) {
            // if there isn't any report, paper is not reviewed
            return false;
        }

        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();
        $this->loadRatings(null, Episciences_Rating_Report::STATUS_COMPLETED);

        if ($review->getSetting('requiredReviewers')) {
            return (count($this->getRatings(null, Episciences_Rating_Report::STATUS_COMPLETED)) >= (int)$review->getSetting('requiredReviewers'));
        }

        $completed_reports = 0;

        foreach ($reports as $report) {
            if ($report->isCompleted()) {
                $completed_reports++;
            }
        }

        return ($completed_reports === count($reports));
    }

    /**
     * @param int|null $status
     * @param bool $forceFiltering
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    public function getReports(int|null $status = null, bool $forceFiltering = false): array
    {
        if (!is_array($this->_reports)) {
            $this->loadReports();
        }

        $reports = $this->_reports;

        // if a status is provided, we remove reports that do not match
        if ($status && $reports) {
            /** @var Episciences_Rating_Report $report */
            foreach ($reports as $id => $report) {
                if ($report->getStatus() !== $status) {
                    unset($reports[$id]);
                }
            }
        }
        return $forceFiltering ? $this->filterReportsByUserRole($reports) : $reports;
    }

    /**
     * @param $reports
     * @return $this
     */
    public function setReports($reports): self
    {
        $this->_reports = $reports;
        return $this;
    }

    /**
     * @return array
     */
    public function loadReports(): array
    {
        $reports = [];
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->from(T_REVIEWER_REPORTS)->where('DOCID = ?', $this->getDocid());

        $result = $db->fetchAll($sql);

        foreach ($result as $row) {
            $report = new Episciences_Rating_Report($row);
            $reports[$report->getUid()] = $report;
        }

        $this->setReports($reports);
        return $reports;
    }

    /**
     * load rating reports
     * @param null $uid
     * @param null $status
     * @return Episciences_Paper
     */
    public function loadRatings($uid = null, $status = null): \Episciences_Paper
    {
        $reports = [];
        foreach (Episciences_Rating_Manager::getList($this->getDocid(), $uid, $status) as $report) {
            $reports[$report->getUid()] = $report;
        }

        return $this->setRatings($reports);
    }

    /**
     * check if at least one reviewer has started his report
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function isBeingReviewed(): bool
    {
        foreach ($this->getReports() as $report) {
            if ($report->isCompleted() || $report->isInProgress()) {
                return true;
            }
        }
        return false;
    }

    /**
     * fetch reviewers
     * @param string|array<int, string>|null $status assignment status(es)
     * @param bool $getCASdata
     * @param bool $vid
     * @return array
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     */
    public function getReviewers($status = null, $getCASdata = false, $vid = false): array
    {
        if (!isset($this->_reviewers)) {
            $reviewers = Episciences_PapersManager::getReviewers($this->getDocid(), $status, $getCASdata, $vid);
            $this->_reviewers = $reviewers;
        }

        return $this->_reviewers;
    }

    /**
     * set article XML (record + local data)
     * @return bool
     * @throws DOMException
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public function updateXml()
    {

        $isAllowedToListOnlyAssignedPapers = Episciences_Auth::isAllowedToListOnlyAssignedPapers();

        $xml = $this->getRecord();

        if (!$xml) {
            return false;
        }

        $dom = new Ccsd_DOMDocument;
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);

        $header = $dom->getElementsByTagName('header')->item(0);

        // Si le noeud episciences existe déjà, on le supprime pour le recréer
        $episciences = $dom->getElementsByTagName('episciences')->item(0);
        if ($episciences) {
            $dom->documentElement->removeChild($episciences);
        }

        // Création du node episciences
        $node = $dom->createElement('episciences');
        $header->parentNode->insertBefore($node, $header);

        // Récupération des infos de la revue
        $oReview = Episciences_ReviewsManager::find($this->getRvid());

        if (!$oReview instanceof Episciences_Review) {
            return false;
        }

        $oReview->loadSettings();

        // Création des éléments et ajout au node episciences
        $node->appendChild($dom->createElement('prefixUrl', PREFIX_URL));
        $node->appendChild($dom->createElement('id', $this->getDocid())); // Identifiant Episciences
        $node->appendChild($dom->createElement('paperId', $this->getPaperid())); // Identifiant unique perenne
        $repositoryIdentifier = Episciences_Repositories::getIdentifier($this->getRepoid(), $this->getIdentifier(), $this->getVersion());


        $oaiPrefixString = 'oai:';

        if ($repositoryIdentifier && str_starts_with($repositoryIdentifier, $oaiPrefixString)) {
            $repositoryIdentifier = substr($repositoryIdentifier, strlen($oaiPrefixString));
        }

        $node->appendChild($dom->createElement('identifier', $repositoryIdentifier)); // Identifiant source
        $node->appendChild($dom->createElement('doi', $this->getDoi())); // DOI
        $node->appendChild($dom->createElement('hasOtherVersions', ($this->getDocid() != $this->getPaperid()) ? 1 : 0));
        $node->appendChild($dom->createElement('tmp', $this->isTmp()));
        $node->appendChild($dom->createElement('review', $oReview->getName()));
        $node->appendChild($dom->createElement('review_code', $oReview->getCode()));
        $node->appendChild($dom->createElement('review_url', SERVER_PROTOCOL . '://' . RVCODE . '.' . DOMAIN));
        $node->appendChild($dom->createElement('version', $this->getVersion()));
        $node->appendChild($dom->createElement('esURL', SERVER_PROTOCOL . '://' . RVCODE . '.' . DOMAIN . '/' . $this->getDocid()));
        $node->appendChild($dom->createElement('docURL', $this->getDocUrl()));
        $mainUrl = $this->getMainPaperUrl();
        // ----  @see [#644]: https://github.com/CCSDForge/episciences/issues/644
        // Named after what it actually holds: whether a downloadable main file URL
        // could be resolved. It used to be called notHasHook, which invited readers
        // to test the repository's hooks instead of the resolved URL.
        $node->appendChild($dom->createElement('hasMainPaperUrl', !empty($mainUrl)));
        $node->appendChild($dom->createElement('paperURL', (string)$mainUrl));
        // ----- end @see [#644]
        $node->appendChild($dom->createElement('volume', $this->getVid()));
        $node->appendChild($dom->createElement('section', $this->getSid()));
        $node->appendChild($dom->createElement('status', $this->getStatus()));
        $node->appendChild($dom->createElement('status_date', $this->getWhen()));
        $node->appendChild($dom->createElement('submission_date', $this->getSubmission_date()));
        $node->appendChild($dom->createElement('publication_date', $this->getPublication_date()));
        $submitter = ($this->getSubmitter()) ? $this->getSubmitter()->getFullName() : null;
        $node->appendChild($dom->createElement('submitter', $submitter));
        $node->appendChild($dom->createElement('uid', $this->getUid()));
        $node->appendChild($dom->createElement('isImported', $this->isImported()));
        $node->appendChild($dom->createElement('acceptance_date', $this->getAcceptanceDate()));
        $node->appendChild($dom->createElement('isAllowedToListAssignedPapers', Episciences_Auth::isSecretary() || $isAllowedToListOnlyAssignedPapers || $this->getUid() === Episciences_Auth::getUid()));
        $node->appendChild($dom->createElement('submissionType', ucfirst($this->getTypeWithKey())));
        $node->appendChild($dom->createElement('docUrlBtnLabel', $this->combineDocUrlLabel()));


        //get licence paper
        if (!empty($this->getDocid())) {
            $licence = Episciences_Paper_LicenceManager::getLicenceByDocId($this->getDocid());
            if ($licence !== "") {
                $node->appendChild($dom->createElement('paperLicence', $licence));
            } elseif ($this->isAllRightsReserved()) {
                // no license, protected by copyright ("No license" of the journal or HAL copyright notice): the
                // stylesheets show it as such and must not fall back to the repository rights
                $node->appendChild($dom->createElement('paperLicenceNone', '1'));
            }
        }
        //author with orcid
        // authors of this version: those of the latest one, unless they were kept apart for it
        $authorEnrich = Episciences_Paper_Authors_ViewFormatter::formatAuthorEnrichmentForViewByPaper($this->_paperId, $this->getAuthorsDocId());
        if (!empty($authorEnrich['template'])) {
            $node->appendChild($dom->createElement('authorEnriched', $authorEnrich['template']));
            $node->appendChild($dom->createElement('authorsOrcid', $authorEnrich['orcid']));
            $node->appendChild($dom->createElement('listAffi', $authorEnrich['listAffi']));
            $node->appendChild($dom->createElement('listAuthors', $authorEnrich['authorsList']));

        } else {
            $node->appendChild($dom->createElement('authorEnriched', ""));
            $node->appendChild($dom->createElement('authorsOrcid', ""));
            $node->appendChild($dom->createElement('listAffi', ""));
            $node->appendChild($dom->createElement('listAuthors', ""));
        }

        // project Funding
        $project = Episciences_Paper_ProjectsManager::formatProjectsForview($this->_paperId);
        if (!empty($project)) {
            $node->appendChild($dom->createElement('funding', $project['funding']));
        } else {
            $node->appendChild($dom->createElement('funding', ""));
        }

        ($this->isAllowedToEditAuthorsOfLatestVersion()) ? $node->appendChild($dom->createElement('rightOrcid', '1'))
            : $node->appendChild($dom->createElement('rightOrcid', "0"));

        $node->appendChild($dom->createElement('isOwner', $this->isOwner()));

        $oVolume = null;

        // fetch volume data
        if ($this->getVid()) {
            $oVolume = $this->getPrimaryVolume();
            if ($oVolume instanceof Episciences_Volume) {
                $node->appendChild($dom->createElement('volumeName', $oVolume->getNameKey()));
            }
        }

        // fetch secondary volume data if the setting is enabled in the review
        $displaySecondaryVolumes = (int)$oReview->getSetting(
                Episciences_Review::SETTING_DISPLAY_SECONDARY_VOLUMES_ON_PUBLIC_PAGE
            ) === 1;

        if ($displaySecondaryVolumes) {
            $otherVolumes = $this->getOtherVolumes();

            if (!empty($otherVolumes)) {
                $secondaryVolumesNode = $dom->createElement('secondaryVolumes');

                foreach ($otherVolumes as $volumePaper) {
                    $oSecondaryVolume = Episciences_VolumesManager::find($volumePaper->getVid());

                    if ($oSecondaryVolume instanceof Episciences_Volume) {
                        $secondaryVolumeNode = $dom->createElement('secondaryVolume');

                        $secondaryVolumeNode->appendChild(
                            $dom->createElement('vid', $volumePaper->getVid())
                        );

                        $secondaryVolumeNode->appendChild(
                            $dom->createElement('name', $oSecondaryVolume->getNameKey())
                        );

                        $secondaryVolumesNode->appendChild($secondaryVolumeNode);
                    }
                }

                $node->appendChild($secondaryVolumesNode);
            }
        }

        // fetch section data
        if ($this->getSid()) {
            $oSection = Episciences_SectionsManager::find($this->getSid());
            if ($oSection) {
                $node->appendChild($dom->createElement('sectionName', $oSection->getNameKey()));
            }
        }


        /**
         * Condition d'affichage du bouton d'abondon du processus de publication
         */

        $canAbandonPublicationProcess = $this->getDocid() &&
            !$this->isDeleted() &&
            !$this->isObsolete() &&
            !$this->isRefused() &&
            !$this->isRemoved() &&
            !$this->isPublished() &&
            (
                Episciences_Auth::isSecretary() ||

                (// activation de l'option + auteur de l'artcile
                    $oReview->getSetting(Episciences_Review::SETTING_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS) &&
                    Episciences_Auth::getUid() == $this->getUid()
                ) ||

                (// activation de l'option + rédacteur de l'article ou rédacteur en chef
                    $oReview->getSetting(Episciences_Review::SETTING_EDITORS_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS) &&
                    array_key_exists(Episciences_Auth::getUid(), $this->getEditors())
                )
            );

        if ($canAbandonPublicationProcess) {
            $node->appendChild($dom->createElement('canAbandonContinuePublicationProcess', true));
        }

        if ($this->isAbandoned() && Episciences_Auth::isSecretary()) {
            $node->appendChild($dom->createElement('isAllowedToContinuePublicationProcess', true));
        }

        // conditions d'affichage du bouton de réattribution de l'article
        // si l'option est activée
        // et qu'il s'agit d'un volume spécial
        // et qu'on est rédacteur de l'article
        if ($this->getDocid() &&
            $oReview->getSetting(Episciences_Review::SETTING_EDITORS_CAN_REASSIGN_ARTICLES) &&
            $oVolume instanceof Episciences_Volume &&
            $oVolume->getSetting(Episciences_Volume::SETTING_SPECIAL_ISSUE) &&
            array_key_exists(Episciences_Auth::getUid(), $this->getEditors(true, true))
        ) {

            // nombre de rédacteurs du volume spécial qui ne sont pas déjà assignés à l'article
            $volume_editors = $oVolume->getAssignableEditors();
            $paper_editors = $this->getEditors();
            $available_editors = 0;
            /** @var Episciences_Editor $editor */
            foreach ($volume_editors as $editor) {
                if (!array_key_exists($editor->getUid(), $paper_editors)) {
                    $available_editors++;
                }
            }

            // si il y en a au moins un, on crée le bouton
            if ($available_editors > 0) {
                $node->appendChild($dom->createElement('reassign_button', true));
            }
        }

        // Conserve l'indentation
        $dom->formatOutput = false;
        $dom->normalizeDocument();

        // Récupère la chaîne XML
        $xml = $dom->saveXML();

        $this->_xml = $xml;

        $this->setXslt($this->getXml());
        $this->setMetadata($this->getXml());

        return true;
    }

    /**
     * fetch article OAI header
     * @return string xml
     */
    public function getOaiHeader(): string
    {
        $cache = self::createMetadataCache();
        $oaiHeaderItem = $this->metadataCacheItem($cache, __FUNCTION__);
        $oaiHeaderItem->expiresAfter(self::CACHE_EXPIRE_OAI_HEADER);

        if (!$oaiHeaderItem->isHit()) {

            $xml = new Ccsd_DOMDocument('1.0', 'utf-8');
            $root = $xml->createElement('header');
            $root->appendChild($xml->createElement('identifier', $this->getOaiIdentifier()));
            $root->appendChild($xml->createElement('datestamp', substr($this->getPublication_date(), 0, 10)));
            // set : journal ET journal:revue
            $root->appendChild($xml->createElement('setSpec', 'journal'));
            $root->appendChild($xml->createElement('setSpec', 'journal:' . Episciences_Review::getData($this->getRvid())['CODE']));
            $xml->appendChild($root);
            $xml->formatOutput = false;
            $xml->substituteEntities = true;
            $xml->preserveWhiteSpace = false;
            $oaiHeaderXml = $xml->saveXML($xml->documentElement);

            $oaiHeaderItem->set($oaiHeaderXml);
            $cache->save($oaiHeaderItem);
        } else {
            $oaiHeaderXml = $oaiHeaderItem->get();
        }

        return $oaiHeaderXml;

    }

    /**
     * fetch article OAI identifier on Episciences
     * @return string
     */
    public function getOaiIdentifier(): string
    {
        return 'oai:' . DOMAIN . ':' . Episciences_Review::getData($this->getRvid())['CODE'] . ':' . $this->getDocid();
    }

    /**
     * @return bool
     * @throws Exception
     */
    public function loadSolrData(): bool
    {
        if (!$this->getDocid()) {
            return false;
        }

        $query = 'q=*%3A*&' . JsonResponse::QUERY_PARAMETERS . '&omitHeader=true&fq=docid:' . $this->getDocid();
        $res = Episciences_Tools::solrCurl($query);
        if ($res) {
            $docs = JsonResponse::decode($res)['response']['docs'] ?? [];
            $solrData = array_shift($docs);
            $this->setSolrData($solrData);
            return true;
        }

        return false;
    }

    /**
     * @param $name
     * @param $value
     * @return $this
     */
    public function setSetting($name, $value): self
    {
        $settings = $this->getSettings();
        $settings[$name] = $value;
        $this->setSettings($settings);
        return $this;
    }

    /**
     * @param null $lang
     * @param bool $forceResult
     * @return mixed|string|null
     * @throws Zend_Exception
     */
    public function getTitle($lang = null, $forceResult = false)
    {
        $result = null;
        if ($lang) {
            $result = $this->getTitleByLanguage($lang);
            if (!$forceResult) {
                return $result;
            }
        }

        if (!$result) {

            $result = $this->getTitleByLanguage(Episciences_Tools::getLocale());

            if (!$result && $this->getMetadata('language')) {
                $language = $this->getMetadata('language');
                if (is_array($language)) {
                    foreach ($language as $locale) {
                        $result = $this->getTitleByLanguage($locale);
                        if ($result) {
                            break;
                        }
                    }
                } else {
                    $result = $this->getTitleByLanguage($language);
                }
            }
            if (!$result) {
                $result = $this->getMetadata('title');
            }
            if (!$result) {
                $result = 'Document sans titre';
            }
        }

        $result = (is_array($result)) ? array_shift($result) : $result;


        return Episciences_Tools::decodeLatex($result);
    }

    /**
     * @param string $language
     * @return string | null
     * @throws Zend_Exception
     */
    private function getTitleByLanguage(string $language): ?string
    {
        $title = $this->getMetadata('title');

        if (is_array($title)) {

            if (array_key_exists($language, $title)) {
                $title = $title[$language];
            } elseif ((int)array_key_first($title) === 0) {
                $title = array_shift($title);
            } else {
                $title = Zend_Registry::get('Zend_Translate')->translate('Document sans titre');
            }

        }

        return $title;
    }

    /**
     * @param null $lang
     * @param bool $forceResult
     * @return mixed|string|null
     * @throws Zend_Exception
     */
    public function getAbstract($lang = null, $forceResult = false)
    {
        $result = null;
        if ($lang) {
            $result = $this->getMetadata('description', $lang);
            if (!$forceResult) {
                return $result;
            }
        }

        if (!$result) {
            $result = $this->getMetadata('description', Episciences_Tools::getLocale());
            if (!$result && $this->getMetadata('language')) {
                $result = $this->getMetadata('description', $this->getMetadata('language'));
            }
            if (!$result) {
                $description = $this->getMetadata('description');
                $result = (is_array($description)) ? array_shift($description) : $description;
            }
            if (!$result) {
                $result = '';
            }
        }

        return trim($result);
    }

    /**
     * return true if xsl is needed, false otherwise
     * @return bool
     */
    public function getWithxsl(): bool
    {
        return $this->_withxsl;
    }

    public function setWithxsl($withxsl): self
    {
        $this->_withxsl = $withxsl;
        return $this;
    }

    /**
     * return rating grid (can be filtered according to visibility level: public, contributor, editor)
     * @param null $visibility_filter
     * @return bool|Episciences_Rating_Grid
     */
    public function getGrid($visibility_filter = null)
    {
        $path = $this->getGridPath();
        if (!$path) {
            return false;
        }

        $grid = new Episciences_Rating_Grid;
        $grid->loadXML($path);

        if ($visibility_filter) {
            $grid = clone $grid;
            if ($grid->getCriteria()) {
                /** @var Episciences_Rating_Criterion $criterion */
                foreach ($grid->getCriteria() as $id => $criterion) {
                    $cVisibility = $criterion->getVisibility();
                    $criterion_visibility = Ccsd_Tools::ifsetor($cVisibility, 'editors');

                    // if criterion_visibility does not match visibility filter, we remove it from the grid
                    if ((is_array($visibility_filter) && !in_array($criterion_visibility, $visibility_filter)) ||
                        (!is_array($visibility_filter) && $visibility_filter != $criterion_visibility)
                    ) {
                        $grid->removeCriterion($id);
                    }
                }
            }
        }

        return $grid;
    }

    /**
     * return rating grid path
     * @return string|bool
     */
    public function getGridPath()
    {
        if (Episciences_GridsManager::gridExists('grid_' . $this->getVid() . '.xml')) {
            return REVIEW_GRIDS_PATH . 'grid_' . $this->getVid() . '.xml';
        }

        if (Episciences_GridsManager::gridExists(REVIEW_GRID_NAME_DEFAULT)) {
            return REVIEW_GRIDS_PATH . REVIEW_GRID_NAME_DEFAULT;
        }

        return false;
    }

    /**
     * Save other volumes
     */
    public function saveOtherVolumes(): void
    {
        Episciences_Volume_PapersManager::updatePaperVolumes($this->getDocid(), $this->getOtherVolumes());
    }

    /**
     * @param bool $force
     * @return array
     */
    public function getOtherVolumes(bool $force = false): array
    {
        if ($force || !is_array($this->_otherVolumes)) {
            $this->loadOtherVolumes();
        }
        return $this->_otherVolumes;
    }

    /**
     * @param array $paper_volumes
     */
    public function setOtherVolumes(array $paper_volumes = []): void
    {
        $this->_otherVolumes = $paper_volumes;
    }

    /**
     * load secondary volumes
     */
    public function loadOtherVolumes()
    {
        $paper_volumes = Episciences_Volume_PapersManager::findPaperVolumes($this->getDocid());
        $this->setOtherVolumes($paper_volumes);
    }

    /**
     * Tells what can be done when the document being submitted is already in the journal.
     *
     * The message is plain text from the command line; on the web, it is HTML: one paragraph of text,
     * followed by a paragraph of actions (buttons) when some are offered.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>|string the result as an array from the command line, JSON encoded otherwise
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public function manageNewVersionErrors(array $options = []): array|string
    {
        $isFromCli = Ccsd_Tools::isFromCli();
        $isMainSubmission = array_key_exists('isNewVersionOf', $options) && !$options['isNewVersionOf']; // first submission

        if ($isFromCli || $this->canManageNewVersion($isMainSubmission)) {
            $result = $this->newVersionOutcome($options, $isMainSubmission, $isFromCli);
        } else {
            // Not the author: no information about the status of the paper
            $result = [
                'canBeReplaced' => false,
                'message' => self::formatNewVersionMessage([self::translateOr(
                    "Vous êtes connecté avec un compte différent de celui ayant été utilisé pour soumettre ce document. Veuillez vous déconnecter et vous reconnecter avec le bon compte pour continuer.",
                    "You’re signed in with a different account than the one used to submit this document. Please sign out and log in with the correct account to continue."
                )], [], $isFromCli),
            ];
        }

        $result['oldIdentifier'] = $this->getIdentifier();
        $result['oldVersion'] = $this->getVersion();
        $result['oldRepoId'] = $this->getRepoid();

        try {
            $jResult = $isFromCli ? $result : json_encode($result, JSON_THROW_ON_ERROR);
        } catch (Exception $e) {
            $jResult = '';
            trigger_error($e->getMessage());
        }

        return $jResult;
    }

    /**
     * The author, or (new version page only) a secretary, an editor or a copy editor of the paper
     * @throws Zend_Db_Statement_Exception
     */
    private function canManageNewVersion(bool $isMainSubmission): bool
    {
        if (!Episciences_Auth::isLogged()) {
            return false;
        }

        $uid = Episciences_Auth::getUid();

        if ($this->getUid() === $uid) {
            return true;
        }

        return !$isMainSubmission
            && (Episciences_Auth::isSecretary() || $this->getEditor($uid) || $this->getCopyEditor($uid));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function newVersionOutcome(array $options, bool $isMainSubmission, bool $isFromCli): array
    {
        $isEpiNotify = !empty($options['isEpiNotify']);
        $status = $this->getStatus();
        $requestedVersion = $options['version'] ?? null;
        // The submission form only replaces a paper in place: a paper further in the publication process is not offered
        // and is reported as such (no new version requested by the journal, so no new version page to point to)
        $isReplaceable = ($isMainSubmission && !$isEpiNotify) ? $this->canBeReplacedInPlace() : $this->canBeReplaced();

        $result = ['canBeReplaced' => false];
        $sentences = [];
        $actions = [];

        if ($status === self::STATUS_ABANDONED) {
            $sentences[] = self::translateOr(
                "Cet article a été abandonné : il ne peut pas être soumis de nouveau. Pour plus d'informations, veuillez contacter le comité éditorial.",
                "This article has been abandoned and cannot be submitted again. For more information, please contact the editorial committee."
            );
        } elseif ($requestedVersion !== null && $requestedVersion > $this->getVersion() && $isReplaceable) {
            $result = $this->replacementValues($isEpiNotify, true);
            $sentences[] = self::translateOr('Souhaitez-vous remplacer la version précédente ?', 'Do you want to replace the previous version?');
            $actions = $isFromCli ? [] : $this->replacementActions($isMainSubmission);
        } elseif ($isMainSubmission && $this->isAwaitingNewVersion()) {
            // The author tries to answer a revision request with the form meant for first submissions
            [$result, $sentences, $actions] = $this->awaitingNewVersionOutcome($isEpiNotify, $isFromCli);
        } elseif (in_array($status, [self::STATUS_BEING_REVIEWED, self::STATUS_REVIEWED, self::STATUS_ACCEPTED], true)) {
            $sentences = [self::statusSentence($status), self::translateOr('Vous ne pouvez pas le modifier.', 'You can not change it.')];
        } elseif ($status === self::STATUS_REFUSED) {
            [$result, $sentences, $actions] = $this->refusedPaperOutcome($options, $isEpiNotify, $isMainSubmission, $isFromCli);
        } elseif ($requestedVersion !== null && $requestedVersion <= $this->getVersion()) {
            $version = 'v' . $this->getVersion();
            $sentences[] = sprintf(
                '%s %s %s',
                self::translateOr('Cette version', 'This version'),
                $isFromCli ? $version : '<strong>' . $version . '</strong>',
                self::translateOr('du document existe déjà dans la revue.', 'of the document already exists in journal.')
            );
            if (!$isFromCli) {
                $actions[] = self::newVersionButton(
                    $this->newVersionExitUrl($isMainSubmission),
                    'fas fa-redo',
                    self::translateOr('Retour', 'Back')
                );
            }
        } else {
            $sentences[] = self::translateOr(
                Episciences_Submit::REPLACEMENT_ERROR_NOT_REPLACEABLE,
                'The publication process of this article is in progress, so you will not be able to replace it.'
            );
        }

        $result['message'] ??= self::formatNewVersionMessage($sentences, $actions, $isFromCli);
        $result['oldDocId'] = (int)$this->getDocid();
        $result['oldPaperStatus'] = (int)$status;

        return $result;
    }

    private function isAwaitingNewVersion(): bool
    {
        $status = $this->getStatus();

        return in_array($status, self::STATUS_WITH_EXPECTED_REVISION, true)
            || in_array($status, self::All_STATUS_WAITING_FOR_FINAL_VERSION, true)
            || $status === self::STATUS_OBSOLETE;
    }

    /**
     * @return array{array<string, mixed>, list<string>, list<string>} result values, sentences, actions
     * @throws Zend_Db_Statement_Exception
     */
    private function awaitingNewVersionOutcome(bool $isEpiNotify, bool $isFromCli): array
    {
        $result = ['canBeReplaced' => false];

        if ($isEpiNotify) {
            if (!$this->isObsolete()) {
                $result[InboxNotifications::PAPER_CONTEXT] = $this;
            } elseif ($latestVersionId = $this->getLatestVersionId()) {
                $result[InboxNotifications::PAPER_CONTEXT] = Episciences_PapersManager::get($latestVersionId, false);
            }

            $result['message'] = '*** New version ***';

            return [$result, [], []];
        }

        if ($isFromCli) {
            return [$result, [self::translateOr(
                'Pour déposer votre nouvelle version, veuillez utiliser le lien figurant dans le courriel qui vous a été envoyé par la revue.',
                'To submit your new version, please use the link in the email you received from the journal.'
            )], []];
        }

        return [
            $result,
            [self::translateOr(
                'Pour déposer votre nouvelle version, veuillez utiliser le lien figurant dans le courriel qui vous a été envoyé par la revue, ou le bouton ci-dessous.',
                'To submit your new version, please use the link in the email you received from the journal, or the button below.'
            )],
            [self::newVersionButton(
                $this->newVersionRequestUrl(),
                'fa-solid fa-link',
                self::translateOr('Répondre à la demande de modification', 'Respond to the revision request'),
                'btn btn-primary btn-sm'
            )],
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @return array{array<string, mixed>, list<string>, list<string>} result values, sentences, actions
     * @throws Zend_Exception
     */
    private function refusedPaperOutcome(array $options, bool $isEpiNotify, bool $isMainSubmission, bool $isFromCli): array
    {
        $review = Episciences_ReviewsManager::find($options['rvId'] ?? RVID);

        if (!$review->getSetting(Episciences_Review::SETTING_CAN_RESUBMIT_REFUSED_PAPER)) {
            return [['canBeReplaced' => false], [self::translateOr(
                'Cet article a déjà été soumis et refusé, merci de contacter le comité editorial.',
                'This article has already been submitted and refused, please contact the editorial committee.'
            )], []];
        }

        $result = $this->replacementValues($isEpiNotify, false);

        if ($isEpiNotify) {
            $result['message'] = '*** Previous paper has been refused: new submission ***';
        }

        return [
            $result,
            [self::translateOr(
                'Cet article a déjà été soumis et refusé. Avez-vous apporté des modifications majeures au document ?',
                'This article has already been submitted and refused. Have you made any major changes to the document?'
            )],
            $isFromCli ? [] : $this->replacementActions($isMainSubmission),
        ];
    }

    /**
     * Values of the paper to replace, sent back with the submission form
     * @param bool $isNewVersion false for the resubmission of a refused paper
     * @return array<string, mixed>
     */
    private function replacementValues(bool $isEpiNotify, bool $isNewVersion): array
    {
        $result = [
            'canBeReplaced' => true,
            'oldPaperId' => $this->getPaperid(),
            'oldVid' => $this->getVid(),
            'oldSid' => $this->getSid(),
        ];

        if ($isNewVersion) {
            $result['submissionDate'] = $this->getSubmission_date();
            $result['oldConceptIdentifier'] = $this->getConcept_identifier();
        }

        if ($isEpiNotify) {
            $result[InboxNotifications::PAPER_CONTEXT] = $this;
            $result['message'] = '*** Update Version ***';
        }

        return $result;
    }

    /**
     * "Replace" (shows the submission form) and "Cancel" buttons
     * @return list<string>
     */
    private function replacementActions(bool $isMainSubmission): array
    {
        $replace = '<button type="button" class="btn btn-primary btn-sm" onclick="hideResultMessage();">';
        $replace .= '<span class="glyphicon glyphicon-ok-circle" aria-hidden="true"></span> ';
        $replace .= htmlspecialchars(self::translateOr('Remplacer', 'Replace'), ENT_QUOTES, 'UTF-8');
        $replace .= '</button>';

        return [
            $replace,
            self::newVersionButton(
                $this->newVersionExitUrl($isMainSubmission),
                'glyphicon glyphicon-remove-circle',
                self::translateOr('Annuler', 'Cancel')
            ),
        ];
    }

    /**
     * Back to the submission form, or to the request of the journal on the page of the paper
     * @throws Zend_Db_Statement_Exception
     */
    private function newVersionExitUrl(bool $isMainSubmission): string
    {
        if ($isMainSubmission) {
            return (new Episciences_View_Helper_Url())->url(['controller' => 'submit', 'action' => 'index']);
        }

        return $this->newVersionRequestUrl();
    }

    /**
     * Page of the latest version of the paper, opened on the section where the author answers the journal
     * (the page unfolds the panel named in the URL fragment)
     * @throws Zend_Db_Statement_Exception
     */
    private function newVersionRequestUrl(): string
    {
        $paper = $this;

        if ($this->isObsolete()) {
            $latestDocId = $this->getLatestVersionId();
            $latest = $latestDocId ? Episciences_PapersManager::get((int)$latestDocId, false) : null;
            $paper = $latest instanceof self ? $latest : $this;
        }

        $url = (new Episciences_View_Helper_Url())->url(['controller' => 'paper', 'action' => 'view', 'id' => $paper->getDocid()]);
        $section = $paper->requestSection();

        return $section === null ? $url : $url . '#' . $section;
    }

    /**
     * Section of the page of the paper where the author answers the current request of the journal
     */
    private function requestSection(): ?string
    {
        $status = $this->getStatus();

        if (in_array($status, self::STATUS_WITH_EXPECTED_REVISION, true)) {
            return self::PAPER_VIEW_SECTION_REVISION_REQUESTS;
        }

        if (in_array($status, self::All_STATUS_WAITING_FOR_FINAL_VERSION, true)) {
            return self::PAPER_VIEW_SECTION_COPY_EDITING;
        }

        return null;
    }

    private static function newVersionButton(string $url, string $icon, string $label, string $class = 'btn btn-default btn-sm'): string
    {
        return sprintf(
            '<a class="%s" href="%s"><span class="%s" aria-hidden="true"></span> %s</a>',
            $class,
            htmlspecialchars($url, ENT_QUOTES, 'UTF-8'),
            $icon,
            htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
        );
    }

    private static function statusSentence(int $status): string
    {
        return match ($status) {
            self::STATUS_BEING_REVIEWED => self::translateOr(
                'Cet article a déjà été soumis et il est en cours de relecture.',
                'This article has been submitted and is waiting for reviewing.'
            ),
            self::STATUS_REVIEWED => self::translateOr("Cet article est en cours d'évaluation.", 'This article is under review.'),
            default => self::translateOr('Cet article a été accepté.', 'This article has been accepted.'),
        };
    }

    /**
     * @param list<string> $sentences
     * @param list<string> $actions HTML buttons, web only
     */
    private static function formatNewVersionMessage(array $sentences, array $actions, bool $isFromCli): string
    {
        $text = implode(' ', $sentences);

        if ($isFromCli) {
            return $text;
        }

        $html = '<p>' . $text . '</p>';

        if ($actions !== []) {
            $html .= '<p class="new-version-actions">' . implode(' ', $actions) . '</p>';
        }

        return $html;
    }

    /**
     * Translation of $text, $fallback when no translator is registered
     */
    private static function translateOr(string $text, string $fallback): string
    {
        try {
            $translator = Zend_Registry::isRegistered('Zend_Translate') ? Zend_Registry::get('Zend_Translate') : null;
        } catch (Zend_Exception) {
            $translator = null;
        }

        return $translator ? (string)$translator->translate($text) : $fallback;
    }

    /**
     * @return bool
     */
    public function isObsolete(): bool
    {
        return ($this->getStatus() === self::STATUS_OBSOLETE);
    }

    /**
     * fetch an copy editor
     * @param $uid
     * @return Episciences_CopyEditor|bool
     * @throws Zend_Db_Statement_Exception
     */
    public function getCopyEditor($uid)
    {
        if (empty($this->_copyEditors)) {
            $this->_copyEditors = Episciences_PapersManager::getCopyEditors($this->getDocid(), true, true);
        }

        return (array_key_exists($uid, $this->_copyEditors));
    }

    /**
     * @param bool $active
     * @param bool $getCASdata
     * @return Episciences_CopyEditor[]
     * @throws Zend_Db_Statement_Exception
     */
    public function getCopyEditors(bool $active = true, bool $getCASdata = false): array
    {
        if (empty($this->_copyEditors) || $getCASdata) {
            $copyEditors = Episciences_PapersManager::getCopyEditors($this->getDocid(), $active, $getCASdata);
            $this->_copyEditors = $copyEditors;
        }

        return $this->_copyEditors;
    }

    /**
     * Free the identifier of this refused paper (and of its previous versions) for its new submission
     */
    private function freeRefusedIdentifier(): bool
    {
        return (bool)Episciences_PapersManager::renameIdentifier(
            $this->getIdentifier(),
            $this->getIdentifier() . self::REFUSED_IDENTIFIER_SUFFIX,
            (int)$this->getPaperid(),
            (int)$this->getRvid()
        );
    }

    /**
     * Whether freeRefusedIdentifier() would rename at least one version, without renaming anything (dry run)
     */
    private function canFreeRefusedIdentifier(): bool
    {
        return Episciences_PapersManager::countIdentifier(
            $this->getIdentifier(),
            (int)$this->getPaperid(),
            (int)$this->getRvid()
        ) > 0;
    }

    /**
     * Give its identifier back to this refused paper when its new submission has not been saved
     */
    public function restoreRefusedIdentifier(): bool
    {
        return (bool)Episciences_PapersManager::renameIdentifier(
            $this->getIdentifier() . self::REFUSED_IDENTIFIER_SUFFIX,
            $this->getIdentifier(),
            (int)$this->getPaperid(),
            (int)$this->getRvid()
        );
    }

    /**
     * @param array $values
     * @return array
     * @throws InvalidArgumentExceptionAlias
     * @throws Zend_Exception
     */
    public function updatePaper(array $values): array
    {
        $status = $this->getStatus(); // previous status
        try {
            $update = [];
            $update['code'] = 0;
            $translator = Zend_Registry::get('Zend_Translate');
            $message = $translator->translate("Aucune modification n'a été enregistrée");
            // current submission
            $paper = new Episciences_Paper([
                'identifier' => $values['search_doc']['docId'],
                'version' => (float)$values['search_doc']['version'],
                'repoId' => (int)$values['search_doc']['repoId'],
                'concept_identifier' => $values['concept_identifier'] ?? null
            ]);

            if ($this->getIdentifier() === $paper->getIdentifier() &&
                $this->getVersion() === $paper->getVersion() &&
                $this->getRepoid() === $paper->getRepoid()) {
                $message .= ' : ';
                $message .= $translator->translate("la version précédente est identique.");
                $update['message'] = $message;
                return $update;
            }

            if (
                !$this->hasConceptIdentifier() ||
                $this->getConcept_identifier() === null
            ) {
                $identifierChanged = $this->getIdentifier() !== $paper->getIdentifier();
            } else {
                $identifierChanged = $this->getConcept_identifier() !== $paper->getConcept_identifier();
            }

            if ($identifierChanged) {
                $message .= ' : ' . $translator->translate("l'identifiant de l'article a changé.");
            } elseif ($this->getRepoid() !== $paper->getRepoid()) {
                $message .= " : ";
                $message .= $translator->translate("l'entrepôt de cet article a changé.");

            } elseif ($paper->getVersion() > $this->getVersion()) {
                $isRefusedIdentifierFreed = false;
                // Inbox dry run: same answer as a real run, but the identifier of the refused paper is not freed
                $isDryRun = !empty($values['isEpiNotify']) && !empty($values['isDryRun']);

                if (
                    $this->canBeReplaced() ||
                    (
                        $status === self::STATUS_REFUSED &&
                        ($isDryRun
                            ? $this->canFreeRefusedIdentifier()
                            : ($isRefusedIdentifierFreed = $this->freeRefusedIdentifier()))
                    )
                ) {

                    // The caller restores the identifier (restoreRefusedIdentifier()) if the new submission is not saved
                    if (isset($values['isEpiNotify']) && $values['isEpiNotify']) {
                        return ['code' => 1, 'message' => 'Okay for the update...'];
                    }

                    $needsRestore = $isRefusedIdentifierFreed;

                    if ($needsRestore) {
                        // saveDoc() redirects and exits on some errors: the identifier is restored at shutdown
                        register_shutdown_function(function () use (&$needsRestore): void {
                            if ($needsRestore) {
                                $needsRestore = false;
                                $this->restoreRefusedIdentifier();
                            }
                        });
                    }

                    $submit = new Episciences_Submit();
                    try {
                        $result = $submit->saveDoc($values);
                        if ($result['code'] !== 0) {
                            $needsRestore = false;
                        }
                    } finally {
                        // Not saved (error returned or thrown): the identifier is restored right away
                        if ($needsRestore) {
                            $needsRestore = false;
                            $this->restoreRefusedIdentifier();
                        }
                    }

                    if ($result['code'] === 0) {
                        $message = $result['message'];
                    } else {
                        $message = $translator->translate("La nouvelle version de votre article a bien été enregistrée.");
                    }

                    $update['code'] = 1;
                    // Pass the docId to allow redirect to the detail page.
                    if (isset($result['docId'])) {
                        $update['docId'] = $result['docId'];
                    }
                    if (!empty($result[Episciences_Submit::RESULT_POST_SAVE_FAILURE])) {
                        $update[Episciences_Submit::RESULT_POST_SAVE_FAILURE] = true;
                    }
                }
            } else {
                $message .= ' : ';
                $message .= $translator->translate("la version de l'article à mettre à jour doit être supérieure à la version précédente.");
            }

            $update['message'] = $message;
            return $update;

        } catch (Exception $e) {
            $translator = Zend_Registry::get('Zend_Translate');
            $message = $translator->translate("Une erreur interne s'est produite, veuillez recommencer.");
            $update['message'] = $message;
            error_log($e->getMessage());
            return $update;
        }
    }

    /**
     * Return an array of title from metadata
     * @return array
     */
    public function getAllTitles(): ?array
    {
        $titles = $this->getMetadata('title');
        if (!is_array($titles)) {
            $titles = [];
        }
        return $titles;
    }

    /**
     * @param $name
     * @param null $key
     * @return mixed|null
     */
    public function getSolrData($name, $key = null)
    {
        $result = null;
        $data = $this->getAllSolrData();

        if (is_array($data) && array_key_exists($name, $data)) {

            if ($key) {
                if (array_key_exists($key, $data[$name])) {
                    $result = $data[$name][$key];
                }
            } else {
                $result = $data[$name];
            }
        }

        return $result;
    }

    /**
     * @param $solrData
     * @return $this
     */
    public function setSolrData($solrData): self
    {
        $this->_solrData = $solrData;
        return $this;
    }

    /**
     * @return array
     */
    public function getAllSolrData()
    {
        return $this->_solrData;
    }

    public function getDataDescriptors(): array|null
    {
        return $this->_data_descriptors;
    }

    public function setDataDescriptors(array $data_descriptors = null): self
    {
        $this->_data_descriptors = $data_descriptors;
        return $this;
    }

    public function getLatestDataDescriptor(): null|\Episciences\Paper\DataDescriptor
    {
        $allDd = $this->getDataDescriptors();

        if (empty($allDd)) {
            return null;
        }

        return $allDd[array_key_first($allDd)];

    }

    /**
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     */
    public function ratingRefreshPaperStatus(): void
    {
        $oldStatus = $this->getStatus();

        $ignoredStatus = [
            self::STATUS_OBSOLETE,
            self::STATUS_REFUSED,
            self::STATUS_WAITING_FOR_MINOR_REVISION,
            self::STATUS_WAITING_FOR_MAJOR_REVISION
        ];

        $ignoredStatus = array_merge($ignoredStatus, self::$_canBeAssignedDOI);

        if (!in_array($oldStatus, $ignoredStatus, true)) {

            // new paper status
            $status = ($this->isReviewed()) ? self::STATUS_REVIEWED : self::STATUS_BEING_REVIEWED;

            if ($oldStatus !== $status) {

                $this->setStatus($status);
                $this->save();
                // log new paper status
                $this->log(Episciences_Paper_Logger::CODE_STATUS, null, ['status' => $status]);

            }

        }
    }

    public function isAcceptedSubmission(): bool
    {
        return in_array($this->getStatus(), self::ACCEPTED_SUBMISSIONS, true);
    }

    /**
     * Returns the last known paper's status  of the last action to stop the publishing process
     * @throws Zend_Exception
     *
     * //loadLastAbandonActionDetail // getLastStatusAtTimeOfAbandon
     */
    public function loadLastAbandonActionDetail(): int
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $sql = $this->loadHistoryQuery('DETAIL')
            ->where('ACTION = ?', Episciences_Paper_Logger::CODE_ABANDON_PUBLICATION_PROCESS)
            ->order('DOCID DESC')
            ->order('DATE DESC')
            ->order('LOGID DESC')
            ->limit(1);

        $jsonDetail = $db?->fetchOne($sql);

        // Lors de la reprise de la publication d'un article, une exception est levée si aucune trace de l'abandon du processus de publication précédemment effectué n'est trouvée
        if (!$jsonDetail) {
            throw new Zend_Exception(sprintf('no sign of abandonment of the publication process [%s]', Episciences_Paper_Logger::CODE_ABANDON_PUBLICATION_PROCESS));
        }

        try {
            $detail = json_decode($jsonDetail, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            Episciences_View_Helper_Log::log($e->getMessage(), LogLevel::CRITICAL);
        }

        return isset($detail['lastStatus']) ? (int)$detail['lastStatus'] : self::STATUS_SUBMITTED;
    }

    /**
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    public function getRatingInvitations(): array
    {
        if ($this->isObsolete()) {
            // fetch all reviewers (when a paper becomes obsolete, reviewers are disabled)
            $this->getReviewers([
                Episciences_User_Assignment::STATUS_ACTIVE,
                Episciences_User_Assignment::STATUS_INACTIVE,
                Episciences_User_Assignment::STATUS_PENDING],
                true);
        } else {
            // fetch active reviewers only, or those with pending invitation
            $this->getReviewers(
                [
                    Episciences_User_Assignment::STATUS_ACTIVE,
                    Episciences_User_Assignment::STATUS_PENDING
                ],
                true);
        }

        // fetch all rating invitations
        $invitations = $this->getInvitations(
            [
                Episciences_User_Assignment::STATUS_ACTIVE,
                Episciences_User_Assignment::STATUS_EXPIRED,
                Episciences_User_Assignment::STATUS_INACTIVE,
                Episciences_User_Assignment::STATUS_PENDING,
                Episciences_User_Assignment::STATUS_CANCELLED,
                Episciences_User_Assignment::STATUS_DECLINED
            ],
            true
        );

        if (array_key_exists(Episciences_User_Assignment::STATUS_ACTIVE, $invitations)) {
            foreach ($invitations[Episciences_User_Assignment::STATUS_ACTIVE] as &$invitation) {
                // try to fetch matching reviewer and reviewing.
                // if not found, skip this invitation
                $reviewer = $this->getReviewer($invitation['UID']);
                if (!$reviewer) {
                    continue;
                }
                $reviewing = $reviewer->getReviewing($this->getDocid());
                if (!$reviewing) {
                    continue;
                }
                $invitation['reviewer']['rating']['status'] = $reviewing->getStatus();
                $invitation['reviewer']['rating']['last_update'] = $reviewing->getUpdateDate();
            }
            unset($invitation);
        }
        return $invitations;
    }

    /**
     * fetch reviewer invitations
     * @param string|string[]|null $status
     * @param bool $sorted
     * @param int $rvId
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    public function getInvitations($status = null, bool $sorted = false, int $rvId = RVID): array
    {
        if (!isset($this->_invitations)) {
            $invitations = Episciences_PapersManager::getInvitations($this->getDocid(), $status, $sorted, $rvId);
            $this->_invitations = $invitations;
        }

        return $this->_invitations;
    }

    /**
     * fetch a reviewer
     * @param $uid
     * @return bool|Episciences_Reviewer
     */
    public function getReviewer($uid)
    {
        if (isset($this->_reviewers[$uid])) {
            return $this->_reviewers[$uid];
        }

        return false;
    }

    /**
     * @param string|null $locale
     * @return string
     * @throws Zend_Exception
     */
    public function formatAuthorsMetadata(string $locale = null): string
    {
        $translator = Zend_Registry::get('Zend_Translate');

        if (empty($locale)) {
            $locale = Zend_Registry::get('lang');
        }

        /** @var string[] $authors */
        $authors = $this->getMetadata('authors');

        if ($authors) {
            $this->trimAuthorsMeta($authors);
        }

        $str = '';
        $length = count($authors);

        switch ($length) {
            case 0:
                return $str;
            case 1:
                return $authors[0];
            default :
                foreach ($authors as $index => $author) {
                    if ($index < $length - 1) {
                        $str .= $author . ' ; ';
                    } else {
                        $str = substr($str, 0, -2) . $translator->translate('et', $locale) . ' ' . $author;
                    }
                }
        }

        return addslashes($str);

    }

    /**
     * Nécessité de nettoyer cette méta pour éviter les erreurs d'encodage JSON par exemple.
     * @param array $meta
     */
    private function trimAuthorsMeta(array &$meta)
    {
        foreach ($meta as $index => $value) {

            $explodedValue = explode(',', $value);
            $out = [];

            foreach ($explodedValue as $expValue) {
                $expValue = trim($expValue);
                if ($expValue !== '') {
                    $out[] = $expValue;
                }
            }

            if (!empty($out)) {
                $meta[$index] = implode(', ', $out);
            } else {
                unset($meta[$index]);
            }
        }
    }

    /**
     * @param string $locale = null (ISO FORMAT)
     * @return false|string
     * @throws Zend_Date_Exception
     * @throws Zend_Exception
     */
    public function buildRevisionDates(string $locale = null)
    {
        $revisionDates = '';
        $previousVersions = $this->getPreviousVersions(true);
        if (!$previousVersions) {
            return $revisionDates;
        }
        ksort($previousVersions);
        /**  @var  Episciences_Paper $paper */
        foreach ($previousVersions as $paper) {
            $revisionDates .= (!$locale) ? date('Y-m-d', strtotime($paper->getWhen())) . '; ' : Episciences_View_Helper_Date::Date($paper->getWhen(), $locale) . '; ';
        }
        return substr($revisionDates, 0, strlen($revisionDates) - 2);
    }

    /**
     * get real paper position in volume. (position in VOLUME_PAPER_POSITION table  + 1)
     * @return int
     */
    public function getPaperPositionInVolume(): int
    {
        $vId = $this->getVid();

        if (!$vId || !$volume = Episciences_VolumesManager::find($vId)) {
            return 0;
        }

        $positions = $volume->getPaperPositions();
        return (array_search($this->getPaperid(), $positions, false) + 1);
    }

    /**
     * git#295
     * @param array $recipients
     * @param int|null $principalRecipient
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    public function extractCCRecipients(array &$recipients = [], int $principalRecipient = null): array
    {
        $CC = [];

        if (!$principalRecipient) {
            foreach ($recipients as $uid => $recipient) {
                if (!$this->getEditor($uid)) {
                    $CC[$uid] = $recipient;
                    unset($recipients[$uid]);
                }
            }
        } else {
            $CC = $recipients;
            unset($CC[$principalRecipient]);
        }

        return $CC;

    }

    /**
     * @return string
     */
    public function getPublicationYear(string $yearFormat = 'Y'): string
    {
        $year = date($yearFormat);
        if ($this->isPublished()) {
            $pubDate = $this->getPublication_date();
            if ($pubDate !== null) {
                $date = DateTime::createFromFormat("Y-m-d H:i:s", $pubDate);
                if ($date !== false) {
                    $year = $date->format($yearFormat);
                }
            }
        }
        return $year;
    }

    /**
     * @return string
     */
    public function getPublicationMonth(): string
    {
        $month = date('m');
        if ($this->isPublished()) {
            $pubDate = $this->getPublication_date();
            if ($pubDate !== null) {
                $date = DateTime::createFromFormat("Y-m-d H:i:s", $pubDate);
                if ($date !== false) {
                    $month = $date->format('m');
                }
            }
        }
        return $month;
    }

    /**
     * @param string $fileName
     * @return Episciences_Paper_File|null
     */
    public function getFileByName(string $fileName): ?Episciences_Paper_File
    {
        if (!$this->hasFilesEnrichment()) {
            return null;
        }

        return Episciences_Paper_FilesManager::findByName($this->_docId, $fileName);

    }

    /**
     * Display group of a linked data: its relation in the stored vocabulary (legacy rows may hold a DataCite type),
     * LINKED_DATA_OTHER_RELATION when it has none or one without equivalent
     */
    private static function linkedDataRelationGroup(Episciences_Paper_Dataset $dataset): string
    {
        $relationship = RelationshipMapper::toCrossref((string)$dataset->getRelationship());

        return $relationship !== null ? ucfirst($relationship) : self::LINKED_DATA_OTHER_RELATION;
    }

    public function getDatasetsFromEnrichment()
    {

        $notFormatedDatasets = $this->getDatasets();
        $formatedDatasets = [];
        $sourcesList = [];
        $iSourceList = 1;
        foreach ($notFormatedDatasets as $unorderedDatasets) {
            /** @var Episciences_Paper_Dataset $unorderedDatasets */
            $typeLd = '';
            if (((string)$unorderedDatasets->getSourceId() === Episciences_Repositories::EPI_USER_ID
                    && $unorderedDatasets->getCode() !== null && $unorderedDatasets->getCode() !== "swhidId_s")
                || ((string)$unorderedDatasets->getSourceId() === Episciences_Repositories::SCHOLEXPLORER_ID)) {
                $typeLd = $unorderedDatasets->getCode();
            } else {
                $typeLd = $unorderedDatasets->getName();
            }
            $sourceLabel = $unorderedDatasets->getSourceLabel($unorderedDatasets->getSourceId());
            if (!array_key_exists($sourceLabel, $sourcesList)) {
                $sourcesList[$sourceLabel] = $iSourceList;
                $iSourceList++;
            }
            switch ($typeLd) {
                case 'publication' :
                case 'dataset' :
                case 'software':
                    $formatedDatasets[$typeLd][self::linkedDataRelationGroup($unorderedDatasets)][$unorderedDatasets->getSourceId()][] = $unorderedDatasets;
                    break;
                default :
                    $formatedDatasets["publication"][self::linkedDataRelationGroup($unorderedDatasets)][$unorderedDatasets->getSourceId()][] = $unorderedDatasets;
                    break;
            }
        }
        if (isset($formatedDatasets['publication'])) {
            $formatedDatasets['publication'] = Episciences_Paper_DatasetsManager::putUserLdFirst($formatedDatasets['publication']);
        }
        if (isset($formatedDatasets['dataset'])) {
            $formatedDatasets['dataset'] = Episciences_Paper_DatasetsManager::putUserLdFirst($formatedDatasets['dataset']);
        }
        if (isset($formatedDatasets['software'])) {
            $formatedDatasets['software'] = Episciences_Paper_DatasetsManager::putUserLdFirst($formatedDatasets['software']);
        }
        if (!empty($formatedDatasets)) {
            $formatedDatasets["listSources"] = $sourcesList;
        }
        return $formatedDatasets;
    }

    public function getDatasetByValue(string $value): ?Episciences_Paper_Dataset
    {

        return Episciences_Paper_DatasetsManager::findByValue($this->_docId, $value);

    }

    /**
     * Safely parse a date string to DateTime object
     *
     * @param string|null $date Date string in 'Y-m-d H:i:s' format
     * @return DateTime|null DateTime object or null if parsing fails or input is null
     */
    private function parseDateSafely(?string $date): ?DateTime
    {
        if ($date === null || $date === '') {
            return null;
        }

        try {
            $dateTime = DateTime::createFromFormat('Y-m-d H:i:s', $date);
            if ($dateTime === false) {
                // Try alternative format without time
                $dateTime = DateTime::createFromFormat('Y-m-d', $date);
            }
            return $dateTime !== false ? $dateTime : null;
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Check if paper is explicitly marked as imported via flag
     *
     * @return bool True if flag is 'imported'
     */
    private function isExplicitlyImported(): bool
    {
        return $this->getFlag() === 'imported';
    }

    /**
     * Check if publication date is before or equal to submission date (data inconsistency)
     *
     * @return bool True if publication_date <= submission_date
     */
    private function isPublicationBeforeSubmission(): bool
    {
        $publicationDate = $this->parseDateSafely($this->getPublication_date());
        $submissionDate = $this->parseDateSafely($this->getSubmission_date());

        if ($publicationDate === null || $submissionDate === null) {
            return false;
        }

        return $publicationDate <= $submissionDate;
    }

    /**
     * Check if submission or publication year is before 2013 (legacy data)
     *
     * @return bool True if either date is before 2013
     */
    private function isBeforeYear2013(): bool
    {
        $publicationDate = $this->parseDateSafely($this->getPublication_date());
        $submissionDate = $this->parseDateSafely($this->getSubmission_date());

        if ($submissionDate !== null && (int)$submissionDate->format('Y') < 2013) {
            return true;
        }

        if ($publicationDate !== null && (int)$publicationDate->format('Y') < 2013) {
            return true;
        }

        return false;
    }

    /**
     * Check for date inconsistencies for published papers:
     * - submission date after the paper creation date (WHEN)
     * - publication date before the acceptance date
     *
     * @return bool True if published paper has date inconsistencies
     */
    private function hasDateInconsistencies(): bool
    {
        if ($this->getStatus() !== self::STATUS_PUBLISHED) {
            return false;
        }

        $whenDate = $this->parseDateSafely($this->getWhen());
        if ($whenDate === null) {
            return false;
        }

        $submissionDate = $this->parseDateSafely($this->getSubmission_date());
        $publicationDate = $this->parseDateSafely($this->getPublication_date());

        // Submission date after creation date (inconsistent)
        if ($submissionDate !== null && $submissionDate > $whenDate) {
            return true;
        }

        // Publication date precedes acceptance date (inconsistent)
        // We previously utilised 'WhenDate'; however, as the publication date may be updated shortly after release - for instance,
        // to accommodate moderation delays on preprint servers - it is more robust to use the acceptance date.
        $acceptanceDate = $this->parseDateSafely($this->getAcceptanceDate());
        if ($publicationDate !== null && $acceptanceDate !== null && $publicationDate < $acceptanceDate) {
            return true;
        }

        return false;
    }

    /**
     * Determine if this paper was imported from another system
     *
     * A paper is considered imported if:
     * 1. It has the 'imported' flag explicitly set, OR
     * 2. It exhibits data inconsistencies characteristic of imported legacy data:
     *    - Publication date is before or equal to submission date
     *    - Either date is from before 2013 (legacy data era)
     *    - For published papers: submission date is after the paper creation date (WHEN),
     *      or publication date is before the acceptance date
     *
     * @return bool True if paper is imported
     */
    public function isImported(): bool
    {
        return $this->isExplicitlyImported()
            || $this->isPublicationBeforeSubmission()
            || $this->isBeforeYear2013()
            || $this->hasDateInconsistencies();
    }

    /**
     * @param int $uid
     * @return string
     */
    public function checkConflictResponse(int $uid): string
    {

        /** @var Episciences_Paper_Conflict $oConflict */
        foreach ($this->getConflicts() as $oConflict) {

            if ($oConflict->getBY() === $uid && $oConflict->getPaperId() === $this->getPaperid()) { // unique in T_PAPER_CONFLICTS table
                return $oConflict->getAnswer();
            }

        }

        return Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];
    }

    /**
     * @param bool $onlyConfirmed
     * @param bool $sortedByAnswer
     * @return array [Episciences_Paper_Conflict]
     */
    public function getConflicts(bool $onlyConfirmed = false, bool $sortedByAnswer = false): array
    {

        if (empty($this->_conflicts)) {
            $this->loadConflicts();
        }


        if ($onlyConfirmed) {

            $this->_conflicts = array_filter($this->_conflicts, static function ($oConflict) {
                /** @var Episciences_Paper_Conflict $oConflict */
                return $oConflict->getAnswer() === Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'];
            });
        }

        if ($sortedByAnswer) {
            $result = [
                Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'] => [],
                Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'] => []
            ];

            /**
             * @var  $index int
             * @var  $oConflict Episciences_Paper_Conflict
             */
            foreach ($this->_conflicts as $oConflict) {

                if ($oConflict->getAnswer() === Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']) {
                    $result[Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']][] = $oConflict;
                } elseif ($oConflict->getAnswer() === Episciences_Paper_Conflict::AVAILABLE_ANSWER['no']) {
                    $result[Episciences_Paper_Conflict::AVAILABLE_ANSWER['no']][] = $oConflict;
                }

            }

            return $result;
        }

        return $this->_conflicts;
    }

    /**
     * @param array $conflicts
     * @return Episciences_Paper
     */
    public function setConflicts(array $conflicts): self
    {
        $this->_conflicts = $conflicts;
        return $this;
    }

    public function isExcluded(): bool
    {
        if (in_array($this->getStatus(), self::DO_NOT_SORT_THIS_KIND_OF_PAPERS, true)) {
            return true;
        }

        return false;
    }

    /**
     * @return bool
     */
    public function isReportsVisibleToAuthor(): bool
    {
        return $this->isOwner() && !in_array($this->getStatus(), [self::STATUS_SUBMITTED, self::STATUS_OK_FOR_REVIEWING, self::STATUS_BEING_REVIEWED, self::STATUS_REVIEWED, self::STATUS_WAITING_FOR_COMMENTS]);


    }

    public function isOwner(): bool
    {
        return Episciences_Auth::getUid() === $this->getUid() || Episciences_Auth::getOriginalIdentity()?->getUid() === $this->getUid();
    }

    public function isAlreadyAcceptedWaitingForAuthorFinalVersion(): bool
    {
        return $this->getStatus() === self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_FINAL_VERSION;

    }

    /**
     * @return void
     */
    public function setRevisionDeadline(): void
    {

        $revisionDeadline = null;

        $revision_requests = Episciences_CommentsManager::getRevisionRequests($this->getDocid());

        if (!empty($revision_requests) && !array_key_exists('replies', current($revision_requests))) {
            $currentDemand = array_shift($revision_requests);
            $revisionDeadline = $currentDemand['DEADLINE'];
        }

        $this->_revisionDeadline = $revisionDeadline;
    }

    /**
     * @return array [Episciences_Paper_Authors]
     * @throws JsonException
     */
    public function getAuthors(): array
    {
        $this->_authors = Episciences_Paper_Authors_Repository::getDecodedAuthors($this->getPaperid(), $this->getAuthorsDocId());

        if (!is_array($this->_authors)) {
            throw new InvalidArgumentException(sprintf("Paper docid: %d getAuthors() expects an array", $this->getDocid()));
        }

        return $this->_authors;
    }

    public function getAuthorsWithAffiNumeric(): array
    {
        $this->_authors = Episciences_Paper_Authors_ViewFormatter::filterAuthorsAndAffiNumeric($this->getPaperid(), $this->getAuthorsDocId());

        return $this->_authors;
    }

    /**
     * Version whose stored authors are read: the authors of a former version are kept apart
     * when they differ from those of the latest version (Episciences_Paper_Authors_Repository)
     */
    private function getAuthorsDocId(): ?int
    {
        $docId = (int)$this->getDocid();

        return $docId > 0 ? $docId : null;
    }

    /**
     * @return string Episciences_Paper_Licence
     */
    public function getLicence(): string
    {
        if (!$this->_licence) {
            $this->_licence = Episciences_Paper_LicenceManager::getLicenceByDocId($this->getDocid());
        }

        return $this->_licence;
    }

    /**
     * @return array [Episciences_Paper_Projects]
     * @throws JsonException
     */
    public function getFundings(): array
    {
        if (!$this->getPaperid()) {
            return [];
        }

        $this->_fundings = Episciences_Paper_ProjectsManager::getProjectWithDuplicateRemoved($this->getPaperid());

        return $this->_fundings;
    }

    /**
     * Fundings of the paper, normalized and merged across sources (OpenAIRE, HAL, ...),
     * with funder identifiers when the funder is known.
     *
     * @return list<FundingReference>
     * @throws JsonException
     */
    public function getFundingReferences(): array
    {
        // the stored rows are read again (cached by the repository, not decoded) to notice a change;
        // their decoding and normalization, needed by several exports of the same paper, are done once
        $rows = $this->getPaperid() ? Episciences_Paper_ProjectsManager::getProjectsByPaperId((int)$this->getPaperid()) : [];

        if ($this->_fundingReferences === null || $this->_fundingReferencesSource !== $rows) {
            $this->_fundingReferences = FundingReferenceFactory::fromStoredList($this->getFundings());
            $this->_fundingReferencesSource = $rows;
        }

        return $this->_fundingReferences;
    }

    /**
     * @return array [Episciences_Paper_Dataset]
     */

    public function getLinkedData(): array
    {
        if (!$this->getDocid()) {
            return [];
        }
        $this->_linkedData = Episciences_Paper_DatasetsManager::getByDocId($this->getDocid());
        return $this->_linkedData;
    }


    public function getLinkedDataByRelation(string $relation = 'isDocumentedBy'): ?\Episciences_Paper_Dataset
    {
        return Episciences_Paper_DatasetsManager::findByrelation($this->getDocid(), $relation);
    }

    /**
     * @throws Zend_Exception
     */
    public function isContributorCanShareArXivPaperPwd(): bool
    {

        return $this->isOwner() && ($this->isOptionalPaperPwd() || $this->isRequiredPaperPwd());

    }

    /**
     * @return bool
     * @throws Zend_Exception
     */
    public function isOptionalPaperPwd(): bool
    {

        $journalSettings = Zend_Registry::get('reviewSettings');

        return
            (
                isset($journalSettings[Episciences_Review::SETTING_ARXIV_PAPER_PASSWORD]) &&
                (int)$journalSettings[Episciences_Review::SETTING_ARXIV_PAPER_PASSWORD] === 1
            ) &&
            empty($this->getPassword()) &&
            $this->getRepoid() === (int)Episciences_Repositories::ARXIV_REPO_ID;
    }

    /**
     * @return bool
     * @throws Zend_Exception
     */

    public function isRequiredPaperPwd(): bool
    {

        $journalSettings = Zend_Registry::get('reviewSettings');

        return
            (
                isset($journalSettings[Episciences_Review::SETTING_ARXIV_PAPER_PASSWORD]) &&
                (int)$journalSettings[Episciences_Review::SETTING_ARXIV_PAPER_PASSWORD] === 2
            ) &&
            empty($this->getPassword()) &&
            $this->getRepoid() === (int)Episciences_Repositories::ARXIV_REPO_ID;
    }

    /**
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    public function getCoAuthors(): array
    {
        return $this->_coAuthors = Episciences_PapersManager::getCoAuthors($this->getDocid());
    }

    public function isCoauthor(): bool
    {
        try {
            $coAuthors = $this->getCoAuthors();
        } catch (Zend_Db_Statement_Exception $e) {
            $coAuthors = [];
            Episciences_View_Helper_Log::log($e->getMessage(), Psr\Log\LogLevel::CRITICAL);
        }

        return
            isset($coAuthors[Episciences_Auth::getUid()]) ||
            (Episciences_Auth::getOriginalIdentity() && isset($coAuthors[Episciences_Auth::getOriginalIdentity()?->getUid()]));
    }

    /**
     * Check if the current user is the paper owner or a co-author
     * Used for access control in author-editor communication feature
     *
     * @return bool
     */
    public function isOwnerOrCoAuthor(): bool
    {
        return $this->isOwner() || $this->isCoauthor();
    }

    /**
     * The logged user is a co-author of this version or of another one of the paper: they never handle it as editorial
     * staff, whatever their roles. Not a right of the author on this version (see isCoauthor()).
     */
    public function isCoAuthorOfAnyVersion(): bool
    {
        return CoAuthoredPapers::among([(int)$this->getDocid()]) !== [];
    }

    /**
     * See isCoAuthorOfAnyVersion(); the versions of a paper all have the same submitter.
     */
    public function isOwnerOrCoAuthorOfAnyVersion(): bool
    {
        return $this->isOwner() || $this->isCoAuthorOfAnyVersion();
    }

    /**
     * Check if a user is assigned as editor or copy editor to this paper.
     * Editors and copy editors are unassigned from a version when a new one is submitted:
     * for a previous version, the assignment is checked on the latest version.
     *
     * @param int $uid
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function isAssignedEditorOrCopyEditor(int $uid): bool
    {
        if ($uid <= 0) { // anonymous visitor: no assignment to look up
            return false;
        }

        if ($this->getEditor($uid) || $this->getCopyEditor($uid)) {
            return true;
        }

        $latestVersion = $this->findLatestVersionForAssignmentCheck();

        return $latestVersion && ($latestVersion->getEditor($uid) || $latestVersion->getCopyEditor($uid));
    }

    /**
     * Check if a user is assigned as editor to this paper.
     * For a previous version, the assignment is checked on the latest version (see isAssignedEditorOrCopyEditor()).
     *
     * @param int $uid
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function isAssignedEditor(int $uid): bool
    {
        if ($uid <= 0) { // anonymous visitor: no assignment to look up
            return false;
        }

        if ($this->getEditor($uid)) {
            return true;
        }

        $latestVersion = $this->findLatestVersionForAssignmentCheck();

        return $latestVersion && $latestVersion->getEditor($uid);
    }

    /**
     * Build the latest version of this paper, only to check its editor and copy editor assignments:
     * the returned object holds the identifiers only, not the paper data.
     * The latest version is looked up once and kept until the docid or the paperid of this object changes,
     * so that the checks share the same object. Its editors and copy editors are fetched by getEditor() and
     * getCopyEditor(), which keep a non-empty list only: an empty list is fetched again at each check.
     *
     * @return Episciences_Paper|null null when this paper is the latest version or when no version is found
     */
    protected function findLatestVersionForAssignmentCheck(): ?Episciences_Paper
    {
        if ($this->_latestVersionForAssignmentCheck !== false) {
            return $this->_latestVersionForAssignmentCheck;
        }

        $latestDocId = (int)$this->getLatestVersionId();

        if ($latestDocId === 0 || $latestDocId === (int)$this->getDocid()) {
            return $this->_latestVersionForAssignmentCheck = null;
        }

        return $this->_latestVersionForAssignmentCheck = (new Episciences_Paper())
            ->setDocid($latestDocId)
            ->setPaperid($this->getPaperid())
            ->setRvid($this->getRvid());
    }

    /**
     * Check if a specific user is a co-author of this paper
     */
    public function isCoAuthorByUid(int $uid): bool
    {
        $assignments = Episciences_User_AssignmentsManager::findAll([
            'ITEMID' => $this->getDocid(),
            'ROLEID' => Episciences_Acl::ROLE_CO_AUTHOR,
            'UID' => $uid
        ]);
        return !empty($assignments);
    }

    public function isEditableVersion(): bool
    {
        return in_array($this->getStatus(), self::EDITABLE_VERSION_STATUS, true);

    }

    public function getBibRef(string $rvCode = null): array
    {

        if (!$rvCode) {
            $journal = Episciences_ReviewsManager::find($this->getRvid());
            $rvCode = $journal instanceof Episciences_Review ? $journal->getCode() : null;
        }

        if (
            $rvCode &&
            (isset(EPISCIENCES_BIBLIOREF['ENABLE']) && EPISCIENCES_BIBLIOREF['ENABLE']) &&
            $this->getDocid() &&
            ($this->isReadyToPublish() || $this->isPublished())
        ) {
            $path = Episciences_ReviewsManager::isNewFrontSwitched($this->getRvid())
                ? '/articles/' . $this->getDocid() . '/download'
                : '/' . $this->getDocid() . '/pdf';
            $urlPdf = SERVER_PROTOCOL . '://' . $rvCode . '.' . DOMAIN . $path;
            // Several exports of the same paper need the references: call the API only once, even when it fails
            return $this->bibRefByUrl[$urlPdf] ??= $this->fetchBibRef($urlPdf);
        }
        return [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchBibRef(string $urlPdf): array
    {
        try {
            return Episciences_BibliographicalsReferencesTools::getBibRefFromApiOrFail($urlPdf);
        } catch (\Episciences\Api\BiblioRefUnavailableException) {
            $this->bibRefUnavailable = true;
            return [];
        }
    }

    /**
     * True when getBibRef() returned no reference because the API did not answer.
     */
    public function isBibRefUnavailable(): bool
    {
        return $this->bibRefUnavailable;
    }

    public function getTypeWithKey(string $key = null): string
    {

        $strType = '';

        if ($key) {
            return $this->_type[$key] ?? $strType;
        }

        if (isset($this->_type[self::TITLE_TYPE])) {
            $strType = $this->_type[self::TITLE_TYPE];
        } elseif (isset($this->_type[self::TYPE_TYPE])) {
            $strType = $this->_type[self::TYPE_TYPE];
        } elseif (isset($this->_type[self::TYPE_SUBTYPE])) {
            $strType = $this->_type[self::TYPE_SUBTYPE];
        }

        return $strType;

    }

    /**
     * Whether the logged user may change the authors' ORCID and affiliations and the linked data of
     * this paper: a secretary, an editor assigned to the paper or, as long as the paper is not
     * published, its owner or a co-author.
     *
     * @throws Zend_Db_Statement_Exception
     */
    public function isAllowedToEditAuthorsAndLinkedData(): bool
    {
        if (!$this->isPublished() && $this->isOwnerOrCoAuthor()) {
            return true;
        }

        // Same rule as PaperEditAccessPolicy::checkAuthorMetadataEdit(): no change with a conflict of interest
        return (Episciences_Auth::isSecretary() || $this->isEditor((int)Episciences_Auth::getUid()))
            && !$this->isConflictDetectedForLoggedUser();
    }

    /**
     * isAllowedToEditAuthorsAndLinkedData() evaluated on the latest version of the paper: the version
     * whose authors the ORCID and affiliation actions change. An obsolete version displays the
     * author controls only if the latest version accepts the change, and if it shows the same authors
     * (the authors of a former version are kept apart when the author list changed).
     *
     * @throws Zend_Db_Statement_Exception
     */
    public function isAllowedToEditAuthorsOfLatestVersion(): bool
    {
        // A new version makes the previous ones obsolete: only those need the latest version
        if ($this->getStatus() !== self::STATUS_OBSOLETE || !$this->getPaperid()) {
            return $this->isAllowedToEditAuthorsAndLinkedData();
        }

        if (Episciences_Paper_Authors_Repository::hasOwnRowForVersion($this->getPaperid(), (int)$this->getDocid())) {
            return false;
        }

        $latestVersion = Episciences_PapersManager::getLastPaper($this->getPaperid(), true);

        return $latestVersion !== null && $latestVersion->isAllowedToEditAuthorsAndLinkedData();
    }

    public function isLatestVersion(): bool
    {
        return $this->getDocid() === (int)$this->getLatestVersionId();
    }

    /**
     * File name of the paper's illustration (graphical abstract), see GraphicalAbstractRepository::find()
     * for its text alternative and license.
     *
     * @param int|string $docId
     */
    public function getGraphical_abstract($docId): ?string
    {
        return GraphicalAbstractRepository::find((int)$docId)?->file;
    }

    public function updateDocument(): Episciences_Paper
    {
        return $this;

    }

    public function displayXml(string $output): bool
    {
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = false;

        $loadResult = $dom->loadXML($output);

        $dom->encoding = 'utf-8';
        $dom->xmlVersion = '1.0';

        if ($loadResult) {
            $output = $dom->saveXML();
            echo $output;
            return true;
        }

        echo '<error>Error loading XML source. Please report to Journal Support.</error>';
        trigger_error('XML Fail in export: ' . $output, E_USER_WARNING);
        return false;
    }

    /**
     * Get a paper citation
     * @return string|null
     * @throws Zend_Exception
     */
    public function getCitation()
    {
        $citation = null;

        // locale selection: english if possible, first available language otherwise
        $languages = Episciences_Tools::getLanguages();
        if (array_key_exists('en', $languages)) {
            $locale = 'en';
        } else {
            reset($languages);
            $locale = key($languages);
        }

        // revue-dev:5 - Epitest, 5 février 2015, Premier Volume

        $review = Episciences_ReviewsManager::find($this->getRvid());

        // load journal translations in context of OAI (eg volumes ; sections)
        if (APPLICATION_MODULE === 'oai') {
            if (is_dir($review->getTranslationsPath()) && count(scandir($review->getTranslationsPath())) > 2) {
                try {
                    Zend_Registry::get('Zend_Translate')->addTranslation($review->getTranslationsPath());
                } catch (Zend_Exception $exception) {
                    error_log($exception->getMessage());
                }
            }
        }

        $citation = $review->getCode() . ':' . $this->getPaperid() . ' - ' . $review->getName() . ', ';
        $citation .= date('Y-m-d', strtotime($this->getPublication_date()));
        if ($this->getVid()) {
            $volume = Episciences_VolumesManager::find($this->getVid());
            if ($volume instanceof Episciences_Volume) {
                $citation .= ', ' . $volume->getName($locale);
            }
        }


        return $citation;
    }

    /**
     *
     * get acceptance date form paper log
     * @return string|null
     */
    public function getAcceptanceDate(): ?string
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $this->loadHistoryByStatuesQuery([self::STATUS_TMP_VERSION_ACCEPTED, self::STATUS_ACCEPTED], 'date');
        $sql->limit(1);
        $result = $db?->fetchOne($sql);
        return $result ?: null;
    }

    /**
     * Get an array of abstracts
     *
     * Repository boilerplate such as HAL's "International audience" marker is no
     * longer filtered here: it is stripped from the raw XML at ingestion
     * (@see Episciences_Repositories_HAL_Hooks::hookCleanXMLRecordInput()), so it
     * never reaches PAPERS.RECORD in the first place.
     *
     * @return array
     */
    public function getAbstractsCleaned()
    {
        $abstracts = [];
        foreach ($this->getAllAbstracts() as $locale => $abstract) {
            if (is_array($abstract)) {
                $abstractLang = array_key_first($abstract);
                $abstractText = array_shift($abstract);
                $abstracts[][$abstractLang] = $this->cleanAbstract($abstractText);
            } else {
                $abstracts[$locale] = $this->cleanAbstract($abstract);
            }
        }
        return $abstracts;
    }

    /**
     * Get array of abstracts
     * @return array
     */
    public function getAllAbstracts(): array
    {
        if ((!$this->_metadata) || (!array_key_exists('description', $this->_metadata))) {
            return [];
        }

        if (!is_array($this->_metadata['description'])) {
            throw new InvalidArgumentException(sprintf("Paper docid: %d getAllAbstracts() expects an array", $this->getDocid()));
        }

        return $this->_metadata['description'];
    }

    /**
     * @param string $abstract
     * @return string
     */
    private function cleanAbstract(string $abstract): string
    {
        return trim(preg_replace("/\r|\n/", " ", $abstract));
    }

    public function forceType(): self
    {
        if ($this->isPublished()) {
            $type = $this->getType();
            if (empty($type) || (isset($type[self::TITLE_TYPE]) && $this->isPreprint())) {
                $this->setType([self::TITLE_TYPE => self::ARTICLE_TYPE_TITLE]);
            }

        }

        return $this;

    }

    public function getClassifications(bool $isSerialized = false): array
    {
        $classificationsList = Episciences_Paper_ClassificationsManager::getClassificationByDocId($this->getDocid());
        $classificationCollection = [];

        foreach ($classificationsList as $classification) {
            $classificationName = $classification['classification_name'];
            if ($classificationName !== msc2020::$classificationName || $classificationName !== jel::$classificationName) {
                $current = ($classificationName === msc2020::$classificationName) ? new msc2020($classification) : new jel($classification);
                $classificationCollection[$classificationName][] = !$isSerialized ? $current : $current->jsonSerialize(false);
            }
        }

        return $classificationCollection;

    }


    public function getDocumentPrivate(): ?array
    {
        return $this->_document_private;
    }


    public function setDocumentPrivate(string $privateDocument = null): self
    {
        if ($privateDocument) {
            try {
                $privateDocument = json_decode($privateDocument, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                trigger_error($e->getMessage());
            }

        }

        $this->_document = $privateDocument;
        return $this;
    }

    private function getJsonV2(): ?string
    {
        try {
            return $this->toJson();
        } catch (Zend_Db_Statement_Exception $e) {
            trigger_error($e->getMessage());
        }
        return null;
    }

    /**
     * Rebuild the "fundref" program decoded from the Crossref export, adding the project titles
     * Crossref has no room for, so that each title stays in the fundgroup of its own funding.
     *
     * The decoded shape is kept (one fundgroup: an object, several: a list) for the clients
     * still reading it; the complete data is exposed under database.current.fundings.
     *
     * @param list<FundingReference> $fundingReferences
     */
    private function processProjects(array &$data, array $fundingReferences): void
    {
        $body = Episciences_Paper_XmlExportManager::BODY_KEY;

        // the Crossref export only produces journal articles
        if (!isset($data[$body][Episciences_Paper_XmlExportManager::JOURNAL_KEY][Episciences_Paper_XmlExportManager::JOURNAL_ARTICLE_KEY]['program'])) {
            return;
        }

        $programs = &$data[$body][Episciences_Paper_XmlExportManager::JOURNAL_KEY][Episciences_Paper_XmlExportManager::JOURNAL_ARTICLE_KEY]['program'];

        if (!is_array($programs)) {
            return;
        }

        $fundref = self::buildFundrefProgramToJson($fundingReferences);

        if (($programs['@name'] ?? null) === 'fundref') {
            $programs = $fundref;
            return;
        }

        foreach ($programs as $index => $program) {
            if (is_array($program) && ($program['@name'] ?? null) === 'fundref') {
                $programs[$index] = $fundref;
                return;
            }
        }
    }

    /**
     * Same fundgroups as the Crossref export (fundings with a funder), each with its project title.
     *
     * @param list<FundingReference> $fundingReferences
     * @return array<string, mixed>
     */
    private static function buildFundrefProgramToJson(array $fundingReferences): array
    {
        $fundGroups = [];

        foreach (FundingReferenceFactory::withFunder($fundingReferences) as $reference) {
            $assertions = [['@name' => 'funder_name', '#' => $reference->funderName]];

            if ($reference->awardNumber !== null) {
                $assertions[] = ['@name' => 'award_number', '#' => $reference->awardNumber];
            }

            if ($reference->awardTitle !== null) {
                $assertions[] = ['@name' => 'project_title', '#' => $reference->awardTitle];
            }

            $fundGroups[] = ['@name' => 'fundgroup', 'assertion' => $assertions];
        }

        return [
            '@name' => 'fundref',
            'assertion' => count($fundGroups) === 1 ? $fundGroups[0] : $fundGroups,
        ];
    }


    private function loadConflicts(): void
    {

        $allConflicts = Episciences_Paper_ConflictsManager::findByPaperId($this->getPaperid(), $this->getRvid());
        $this->_conflicts = $allConflicts;

    }

    public function loadDataDescriptors(bool $force = false): void
    {
        if ($this->isDataSetOrSoftware()) {

            if ($force || !$this->_data_descriptors) {
                $this->setDataDescriptors(DataDescriptorManager::getByDocId($this->getDocid()));
            }
        }
    }

    public function isDataSetOrSoftware(): bool
    {
        return $this->isDataset() || $this->isSoftware();
    }

    public function isSoftware(): bool
    {
        return $this->getType()[self::TITLE_TYPE] === self::SOFTWARE_TYPE_TITLE;
    }

    public function isDataset(): bool
    {
        return
            Episciences_Repositories::isDataverse($this->getRepoid()) ||
            $this->getType()[self::TITLE_TYPE] === self::DATASET_TYPE_TITLE;
    }

    public function isPreprint(): bool
    {
        return in_array($this->_type[self::TITLE_TYPE], self::PREPRINT_TYPES, true);
    }


    public function getOwner(): ?Episciences_User
    {

        $owner = new Episciences_User();
        try {
            $owner->find($this->getUid());
        } catch (Zend_Db_Statement_Exception $e) {
            trigger_error($e->getMessage());
        }

        if (!$owner->getUid()) {
            return null;
        }

        return $owner;

    }

    /**
     * Whether this paper's files are mirrored into the PAPER_FILES table, which
     * only repositories declaring FilesEnrichmentInterface do.
     *
     * Never use $this->hasHook for that: it is true as soon as the repository has
     * a hooks class, whatever that class actually implements.
     */
    public function hasFilesEnrichment(): bool
    {
        return Episciences_Repositories::hasFilesEnrichment($this->getRepoid());
    }

    /**
     * Whether this paper's repository exposes concept identifiers, i.e. a single
     * stable identifier shared by every version of a record.
     */
    public function hasConceptIdentifier(): bool
    {
        return Episciences_Repositories::hasConceptIdentifier($this->getRepoid());
    }

    /**
     * returns the repository url to the main paper's file
     * @return string|null
     */

    public function getMainPaperUrl(): ?string
    {
        if ($this->isTmp()) {
            return null;
        }

        if ($this->isDataSetOrSoftware()) {
            return $this->getDataDescriptorUrl();
        }

        if ($this->hasFilesEnrichment()) {

            $mainFile = Episciences_Paper_FilesManager::getMainFile($this->getDocid());

            if ($mainFile) {
                return Episciences_Repositories::isDataverse($this->getRepoid()) ? $mainFile->getDownloadLike() : $mainFile->getSelfLink();
            }

            return null;

        }

        return $this->getPaperUrl();

    }


    /**
     * returns the repository DD url file
     * @return string|null
     */

    public function getDataDescriptorUrl(): ?string
    {
        if (!$this->isDataSetOrSoftware()) {
            return null;
        }

        $linkedData = $this->getLinkedDataByRelation();

        if (
            $linkedData &&
            strtoupper($linkedData->getName()) === Episciences_Repositories::HAL_LABEL) {
            $ldVal =$linkedData->getValue();
            $pattern = '#v(\d+)#i';
            preg_match($pattern, $ldVal, $matches);
            $version = (float)($matches[1] ?? 1);
            $identifierWithoutVersion = preg_replace($pattern, '', $ldVal);
            return Episciences_Repositories::getPaperUrl(Episciences_Repositories::HAL_REPO_ID, $identifierWithoutVersion, $version);
        }

        return null;

    }

    public function canBeReplaced(): bool
    {
        return in_array($this->getStatus(), [self::STATUS_SUBMITTED, self::STATUS_OK_FOR_REVIEWING, self::STATUS_CE_READY_TO_PUBLISH, self::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION], true);
    }

    /**
     * Whether the submission form can replace this paper by a new version, keeping its row
     */
    public function canBeReplacedInPlace(): bool
    {
        return in_array($this->getStatus(), self::STATUS_REPLACEABLE_IN_PLACE, true);
    }

    private function combineDocUrlLabel(): string
    {

        $docUrlLabel = 'Voir la page du document sur';

        if ($this->isDataSetOrSoftware()) {
            if ($this->isSoftware()) {
                $docUrlLabel = 'Voir le logiciel sur';
            } else {
                $docUrlLabel = 'Voir le jeu de données sur';
            }
        }

        $docUrlLabel = Ccsd_Tools::translate($docUrlLabel);
        $docUrlLabel .= ' ';
        $docUrlLabel .= Episciences_Repositories::getLabel($this->getRepoid());
        return $docUrlLabel;

    }

    public function getStatusLabelFromDictionary(): string
    {
        return self::STATUS_DICTIONARY[$this->getStatus()] ?? 'unknown';
    }

    private function enqueueNextRevalidationForStatus(): void
    {
        $journal = Episciences_ReviewsManager::find($this->getRvid());
        if ($journal === false) {
            return;
        }

        $rvcode = $journal->getCode();
        $docId  = (int) $this->getDocid();

        switch ($this->getStatus()) {
            case self::STATUS_PUBLISHED:
                \Episciences\Next\RevalidationService::enqueueTags($rvcode, [
                    "article-{$docId}",
                    "articles-{$rvcode}",
                    "articles-accepted-{$rvcode}",
                ]);
                break;

            case self::STATUS_ACCEPTED:
            case self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_FINAL_VERSION:
            case self::STATUS_ACCEPTED_WAITING_FOR_MAJOR_REVISION:
            case self::STATUS_ACCEPTED_FINAL_VERSION_SUBMITTED_WAITING_FOR_COPY_EDITORS_FORMATTING:
            case self::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION:
            case self::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION:
                \Episciences\Next\RevalidationService::enqueueTags($rvcode, [
                    "article-{$docId}",
                    "articles-accepted-{$rvcode}",
                ]);
                break;

            case self::STATUS_DELETED:
            case self::STATUS_REMOVED:
                \Episciences\Next\RevalidationService::enqueueTags($rvcode, [
                    "article-{$docId}",
                    "articles-{$rvcode}",
                ]);
                break;

            default:
                \Episciences\Next\RevalidationService::enqueueTag($rvcode, "article-{$docId}");
                break;
        }
    }

    private function postPaperStatus(): void
    {

        $journal = Episciences_ReviewsManager::find($this->getRvid());
        // This parameter must be activated directly in the database
        $isPostStatusEnabled = $journal->getSetting(Episciences_Review::SETTING_POST_PAPER_STATUS) === '1';

        if (!$isPostStatusEnabled) {
            return;
        }

        $data = [
            'docid' => $this->getDocid(),
            'paperid' => $this->getPaperid(),
            'version' => $this->getVersion(),
            'status' => $this->getStatus(),
            'statusLabel' => $this->getStatusLabelFromDictionary()
        ];

        $queue = new QueueMessage([
            'rvcode' => $journal->getCode(),
            'message' => $data,
            'type' => QueueMessageManager::TYPE_STATUS_CHANGED
        ]);

        $queue->send();
    }

    /**
     * Add the SPDX license label ("name") to every license_ref entry of the AccessIndicators program.
     *
     * @param array<string, mixed> $target
     */
    private function completeInfoLicense(array &$target): void
    {
        $licenseRefs = &$this->findAccessIndicatorsLicenseRefs($target);

        if ($licenseRefs === null) {
            return;
        }

        $resolver = null;
        $resolvedNames = [];

        // Single <license_ref> is decoded as an associative array; multiple as a list
        if (isset($licenseRefs['#'])) {
            $this->addLicenseName($licenseRefs, $resolver, $resolvedNames);
            return;
        }

        foreach ($licenseRefs as &$license) {
            if (is_array($license)) {
                $this->addLicenseName($license, $resolver, $resolvedNames);
            }
        }
        unset($license);
    }

    /**
     * Return a reference to the AccessIndicators program's license_ref node in a decoded Crossref array,
     * regardless of its position among other programs (e.g. fundref, relations).
     *
     * @param array<string, mixed> $target
     * @return array<mixed>|null
     */
    private function &findAccessIndicatorsLicenseRefs(array &$target): ?array
    {
        $null = null;
        $body = Episciences_Paper_XmlExportManager::BODY_KEY;
        $journal = Episciences_Paper_XmlExportManager::JOURNAL_KEY;
        $article = Episciences_Paper_XmlExportManager::JOURNAL_ARTICLE_KEY;

        if (!isset($target[$body][$journal][$article]['program']) || !is_array($target[$body][$journal][$article]['program'])) {
            return $null;
        }

        $programs = &$target[$body][$journal][$article]['program'];

        // Single <program> is decoded as an associative array; multiple as a list
        if ($this->isAccessIndicatorsProgram($programs)) {
            return $programs['license_ref'];
        }

        foreach ($programs as &$program) {
            if (is_array($program) && $this->isAccessIndicatorsProgram($program)) {
                return $program['license_ref'];
            }
        }
        unset($program);

        return $null;
    }

    /**
     * @param array<mixed> $program
     */
    private function isAccessIndicatorsProgram(array $program): bool
    {
        return ($program['@name'] ?? null) === 'AccessIndicators'
            && isset($program['license_ref'])
            && is_array($program['license_ref']);
    }

    /**
     * @param array<string, mixed> $license
     * @param array<string, string> $resolvedNames
     */
    private function addLicenseName(array &$license, ?LicenseSpdxResolver &$resolver, array &$resolvedNames): void
    {
        if (!isset($license['#']) || !is_string($license['#'])) {
            return;
        }

        $url = $license['#'];

        if (!array_key_exists($url, $resolvedNames)) {
            $resolvedNames[$url] = $this->resolveLicenseName($url, $resolver);
        }

        $license['name'] = $resolvedNames[$url];
    }

    private function resolveLicenseName(string $url, ?LicenseSpdxResolver &$resolver): string
    {
        $code = LicenseSpdxResolver::urlToSpdxCode($url);

        if ($code === '') {
            $resolver ??= new LicenseSpdxResolver();
            $resolved = $resolver->resolve($url);
            $code = $resolved !== LicenseSpdxResolver::NO_ASSERTION ? $resolved : '';
        }

        if ($code === '') {
            return '';
        }

        return (new LicenseCode(['code' => $code, 'name' => null]))->getName() ?? '';
    }

    /**
     * License problem to report for an accepted paper, null if there is none:
     * - LICENSE_CHECK_MISSING: no license
     * - LICENSE_CHECK_MISMATCH: the license is not one of the journal allowed licenses
     * - LICENSE_CHECK_UNRECOGNIZED: the license cannot be resolved to an SPDX code (journal without license constraint)
     *
     * The journal default license is only pre-selected in the license form: it is not a constraint.
     *
     * @param Episciences_Review|null $review journal of the paper; loaded if null
     */
    public function getLicenseCheckStatus(?Episciences_Review $review = null): ?string
    {
        if ($this->isTmp() || !$this->getAcceptanceDate()) {
            return null;
        }

        // a manually saved SPDX code counts as a license, even without a license URL
        $code = $this->getSpdxLicenseCode();

        if (!$this->getLicence() && $code === null) {
            // no license, chosen by the journal: nothing to ask for
            return $this->isNoLicenseChosen() ? null : self::LICENSE_CHECK_MISSING;
        }

        $review ??= $this->findReview();

        // empty: no restriction
        $allowedLicenses = $review?->getAllowedLicenses() ?? [];

        if ($allowedLicenses !== [] && ($code === null || !LicenseManager::containsCode($code, $allowedLicenses))) {
            return self::LICENSE_CHECK_MISMATCH;
        }

        return $code === null ? self::LICENSE_CHECK_UNRECOGNIZED : null;
    }

    /**
     * True if the journal has chosen to leave the paper without license (see Episciences_Paper_LicenceManager::NO_LICENSE)
     */
    public function isNoLicenseChosen(): bool
    {
        return Episciences_Paper_LicenceManager::isNoLicenseChosen((int)$this->getDocid());
    }

    /**
     * True if the paper is without license but protected by copyright: "No license" of the journal, or HAL copyright
     * notice (see Episciences_Paper_LicenceManager::isAllRightsReserved())
     */
    public function isAllRightsReserved(): bool
    {
        return Episciences_Paper_LicenceManager::isAllRightsReserved((int)$this->getDocid());
    }

    /**
     * SPDX code of the license: the code saved manually takes precedence,
     * otherwise it is resolved from the license URL (repository or enrichment).
     */
    public function getSpdxLicenseCode(): ?string
    {
        $code = LicenseCodeManager::getCode($this->getDocid());

        if (is_string($code) && $code !== '') {
            return $code;
        }

        $licence = (string)$this->getLicence();

        if ($licence === '') {
            return null;
        }

        $code = (new LicenseSpdxResolver())->resolve($licence);

        return $code !== LicenseSpdxResolver::NO_ASSERTION ? $code : null;
    }

    /**
     * Journal of the paper; null if it cannot be found
     */
    public function findReview(): ?Episciences_Review
    {
        $review = Episciences_ReviewsManager::find($this->getRvid());

        return $review instanceof Episciences_Review ? $review : null;
    }

    public function isAllowedToEditMasterFile(): bool
    {
        if ($this->isOwner()) {
            return true;
        }

        // Same rule as PaperEditAccessPolicy::checkMasterFileEdit(): no change with a conflict of interest
        return (Episciences_Auth::isSecretary() || $this->isEditor(Episciences_Auth::getUid()))
            && !$this->isConflictDetectedForLoggedUser();
    }


    /**
     * Whether the logged user has a conflict of interest on this paper (journal COI setting applied)
     */
    public function isConflictDetectedForLoggedUser(): bool
    {
        return PaperConflictChecker::isDetected($this);
    }

    /**
     * Files mirrored from the repository, or several files attached to a temporary version
     */
    public function isEligibleForMasterFileChoice(): bool
    {
        if (!$this->hasFilesEnrichment()) {
            return $this->isTmp()
                && FileList::fromIdentifier((string)$this->getIdentifier())?->hasSeveralFiles() === true
                && $this->isAllowedToEditMasterFile();
        }

        return
            !$this->isDataSetOrSoftware() &&
            count($this->getFiles()) > 0 &&
            $this->isAllowedToEditMasterFile();
    }


    /**
     * Updates a nested value in a JSON document column
     *
     * @param string $jsonPath JSON path(ie: '$.database.current.mainPdfUrl')
     * @param mixed  $value    Value to insert
     *
     * @return bool
     * @throws Exception
     */
    public function updateNestedJsonDocument(
        string $jsonPath,
        mixed $value
    ): bool {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $jsonValue = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $sql = sprintf(
            'UPDATE `%s` SET `%s` = JSON_SET(`%s`, ?, CAST(? AS JSON)) WHERE DOCID = ?',
            T_PAPERS,
            self::JSON_DOCUMENT_COLUMN,
            self::JSON_DOCUMENT_COLUMN
        );

        return $db?->prepare($sql)->execute([
            $jsonPath,
            $jsonValue,
            $this->getDocid()
        ]) ?? false;
    }

}





