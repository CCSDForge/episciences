<?php

use Episciences\DataSet;
use Episciences\Files\File;
use Episciences\Files\Uploader;
use Episciences\Hal\HalTeiSource;
use Episciences\Paper\DataDescriptor;
use Episciences\Paper\DataDescriptorManager;
use Episciences\Paper\LinkedDataNotStoredException;
use Episciences\Paper\PartiallyStoredException;
use Episciences\Paper\Spdx\EnrichmentLicense;
use Episciences\Paper\Record\TitleNormalizer;
use Episciences\Paper\RelationshipMapper;
use Episciences\Repositories\HAL\TeiLinkedDataParser;
use Episciences\Repositories\OaiAccess;
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;
use Episciences\Submit\Checklist\ChecklistFormBuilder;
use Episciences\Submit\Checklist\ChecklistProvider;
use Episciences\Submit\SubmittedRecord;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Cache\InvalidArgumentException as InvalidArgumentExceptionAlias;

class Episciences_Submit
{
    /** @var (callable(int): bool)|null see setJsonDocumentRefresher() */
    private static $jsonDocumentRefresher = null;

    public const SUBMIT_DOCUMENT_LABEL = 'Proposer un document';

    public const CSRF_TOKEN_ELEMENT_NAME = 'csrf_token';
    public const COVER_LETTER_FILE_ELEMENT_NAME = 'file_comment_author';
    public const COVER_LETTER_COMMENT_ELEMENT_NAME = 'author_comment';
    public const DD_FILE_ELEMENT_NAME = 'file_data_descriptor';
    /** Hidden field holding the repository enrichment (JSON object), filled by public/js/submit/functions.js */
    public const ENRICHMENT_ELEMENT_NAME = 'h_enrichment';
    // The files and the linked data hooks of these repositories use the same repository record
    private const FILES_AND_LINKED_DATA_SHARED_RECORD_REPOSITORIES = [
        Episciences_Repositories::ZENODO_REPO_ID,
        Episciences_Repositories::BAOBAB_REPO_ID,
    ];
    public const DD_PREVIOUS_VERSION_STR = 'previous_dataset_version_number';
    protected $_db = null;
    public const POSTED_VOLUME_KEY = 'volumes';
    public const POSTED_SECTION_KEY = 'sections';
    /**
     * Key of a saveDoc() result: set when a step of the processing that follows the save failed
     * (files, linked data, authors or enrichment, see processSavedPaper())
     */
    public const RESULT_POST_SAVE_FAILURE = 'postSaveFailure';
    public const POST_SAVE_FAILURE_MESSAGE = "Votre article a bien été enregistré, mais une partie de ses données (fichiers, données liées, auteurs ou enrichissements) n'a pas pu être enregistrée : merci de contacter la revue.";
    // Shown to the journal staff who posted the new version of a paper in place of its author
    public const POST_SAVE_FAILURE_MESSAGE_STAFF = "La nouvelle version a bien été enregistrée, mais une partie de ses données (fichiers, données liées, auteurs ou enrichissements) n'a pas pu être enregistrée : mettez à jour ses métadonnées depuis la page de l'article.";
    /** Key of getDoc()'s result naming where the record comes from, when not from the repository itself */
    public const RECORD_SOURCE = 'recordSource';
    /** Versions of the document given by the fallback source (internal to getDoc()) */
    private const FALLBACK_VERSIONS = 'fallbackVersions';
    private const FALLBACK_LATEST_VERSION = 'fallbackLatestVersion';

    /** @var null|callable(string): Episciences_Oai_Client */
    private static $oaiClientFactory = null;


    /**
     * Validate cover letter file requirement.
     * When required (value = 2), the cover letter file must be provided.
     * Note: The comment field is always optional and not controlled by this setting.
     *
     * @param array $post POST data
     * @return true|string Returns true if valid, or error message string if invalid
     * @throws Zend_Db_Statement_Exception
     */
    public static function validateCoverLetterRequirement(array $post): bool|string
    {
        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();
        $coverLetterRequirement = $review->getCoverLetterRequirement();

        // Only validate if cover letter is required
        if ($coverLetterRequirement !== Episciences_Review::COVER_LETTER_REQUIREMENT_REQUIRED) {
            return true;
        }

        $file = $_FILES[self::COVER_LETTER_FILE_ELEMENT_NAME]['name'] ?? '';

        // Cover letter file must be provided
        if (empty($file)) {
            return Zend_Registry::get('Zend_Translate')
                ->translate("Une lettre d'accompagnement est requise. Veuillez joindre un fichier.");
        }

        return true;
    }

    public function __construct()
    {
        $this->_db = Zend_Db_Table_Abstract::getDefaultAdapter();
    }

    /**
     * @param array $settings
     * @return Ccsd_Form
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */

    public static function getForm(array $settings = []): \Ccsd_Form
    {
        $translator = Zend_Registry::get('Zend_Translate');
        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();

        $form = new Ccsd_Form();
        $form->setAttrib('enctype', 'multipart/form-data'); // Possibilite de joindre un fichier
        $form->addElementPrefixPath('Episciences_Form_Decorator', 'Episciences/Form/Decorator/', 'decorator');
        $form->setName('submit_doc');
        $form->setAttrib('class', 'form-horizontal');
        $form->getDecorator('FormRequired')->setOption('style', 'margin-top: 20px; margin-bottom: 20px;');
        $form->getDecorator('FormRequired')->setOption('id', 'form_required'); // (voir js/submit/function.js)

        // Recherche du document (subform) **************************************************************************
        $subform = new Ccsd_Form_SubForm();

        $options = self::getRepositoriesLabels($settings);

        $repIdElementOptions = [
            'label' => 'Archive',
            'multiOptions' => $options,
            'style' => 'width:auto;',
        ];

        $docIdElementOptions = [
            'label' => 'Identifiant du document',
            'required' => true,
            'description' => $translator->translate("Saisir l'identifiant du document") . '.',
            'style' => 'width:auto; text-align:center;',
        ];

        // Select: repositories
        $subform->addElement('select', 'repoId', $repIdElementOptions);

        unset($options);

        // Champ texte : identifiant du document
        $subform->addElement('text', 'docId', $docIdElementOptions);

        // Champ texte : version du document
        $subform->addElement('text', 'version', [
            'label' => 'Version',
            'required' => false,
            'description' => $translator->translate("Saisir la version du document (nombre uniquement)."),
            'value' => '',
            'style' => 'width:17%;']);

        // Bouton : Rechercher
        $subform->addElement('button', 'getPaper', [
            'label' => 'Rechercher',
            'class' => 'btn btn-primary',
            'style' => 'width:auto;',
            'decorators' => [
                ['ViewHelper', ['class' => 'form-control input']],
                ['HtmlTag', ['tag' => 'div', 'class' => "col-md-9 col-md-offset-3"]]
            ]
        ]);

        $form->addSubForm($subform, 'search_doc');
        $form->getSubForm('search_doc')->setDecorators([
            'FormElements',
            [['wrapper2' => 'HtmlTag'], ['tag' => 'div', 'class' => 'panel-body']],
            [['wrapper1' => 'HtmlTag'], ['tag' => 'div', 'class' => 'panel panel-default', 'id' => 'searchForm']],
        ]);


        // Formulaire de soumission du document ***********************************************************************
        $group = [];
        $xml = new Zend_Form_Element_Hidden('xml');
        $xml->setDecorators(['ViewHelper']);
        $form->addElement($xml);
        $group[] = 'xml';

        $form->addElement('hidden', self::ENRICHMENT_ELEMENT_NAME,
            ['decorators' => [
                'ViewHelper',
            ]]);

        // Si il s'agit d'un nouveau document (et non une nouvelle version)
        if (!array_key_exists('newVersionOf', $settings)) {

            // Code pour soumission dans un volume spécial (si la revue l'autorise) *******
            if (array_key_exists(Episciences_Review::SETTING_SPECIAL_ISSUE_ACCESS_CODE, $settings) && $settings[Episciences_Review::SETTING_SPECIAL_ISSUE_ACCESS_CODE] == 1) {

                $submit_code = '<div class="input-group-btn"><span id="submit-code" style="margin-left: 5px;"></span></div>';
                // Code d'accès au volume spécial
                $form->addElement('text', 'specialIssueAccessCode', [
                    'label' => 'Code pour soumission dans un volume spécial :',
                    'decorators' => [
                        ['ViewHelper', ['class' => 'form-control input-sm']],
                        [['submit-code' => 'Html'],
                            ['html' => $submit_code, 'placement' => 'append']],
                        'Errors',
                        ['Description', ['tag' => 'span', 'class' => 'help-block']],
                        ['HtmlTag', ['tag' => 'div', 'class' => "col-md-9 input-group", 'style' => 'width: 33%']],
                        ['Label', ['tag' => 'label', 'class' => "col-md-3 control-label"]]
                    ]]);
                $group[] = 'specialIssueAccessCode';
            }

            // Choix du volume par l'auteur (si la revue l'autorise) *******
            if (array_key_exists(Episciences_Review::SETTING_CAN_CHOOSE_VOLUME, $settings) && $settings[Episciences_Review::SETTING_CAN_CHOOSE_VOLUME] == 1) {
                // Récupération des volumes
                $options = $review->getVolumesOptions();

                if (!empty(array_slice($options, 1))) {
                    // Volume dans lequel déposer l'article (select)
                    $form->addElement('select', 'volumes', [
                        'label' => 'Proposer pour le volume :',
                        'multiOptions' => $options,
                        'style' => 'width:33%']);
                    /** @var Zend_Form_Element_Select $volumeElement */
                    $volumeElement = $form->getElement('volumes');
                    $volumeElement->setRegisterInArrayValidator(false);
                    $group[] = 'volumes';
                }

                unset($options);
            }

            // En fonction des parametres de la revue , l'auteur pourrait choisir la section
            if (array_key_exists(Episciences_Review::SETTING_CAN_PICK_SECTION, $settings) && $settings[Episciences_Review::SETTING_CAN_PICK_SECTION] > 0) {
                // Choix de la rubrique par l'auteur ********
                // Récupération des rubriques
                $sections = Episciences_SectionsManager::getList();
                $options = ['Hors rubrique'];
                /** @var Episciences_Section $oSection */
                foreach ($sections as $oSection) {
                    $oSection->loadSettings();
                    if ($oSection->getSetting('status') == 1) {
                        $options[$oSection->getSid()] = $oSection->getNameKey();
                    }
                }
                if (!empty($sections)) {
                    // Rubrique dans laquelle déposer l'article (select)
                    $elementOptions = [
                        'label' => 'Proposer dans la rubrique :',
                        'multiOptions' => $options,
                        'style' => 'width:33%'
                    ];

                    if ($review->getSetting(Episciences_Review::SETTING_CAN_PICK_SECTION) == 2) {
                        $elementOptions['required'] = true;
                    }

                    $form->addElement('select', 'sections', $elementOptions);
                    $group[] = 'sections';
                }

                unset($options);
            }

            // Choix des relecteurs par l'auteur (si la revue l'autorise) ********
            if (array_key_exists(Episciences_Review::SETTING_CAN_SUGGEST_REVIEWERS, $settings) && $settings[Episciences_Review::SETTING_CAN_SUGGEST_REVIEWERS]) {

                $form->addElement('multiTextSimple', 'suggestReviewers', [
                    'style' => 'width: 33%',
                    'label' => 'Je souhaite être relu par : ',
                    'display' => 'advanced'
                ]);
                $group[] = 'suggestReviewers';
            }


            // Relecteurs non désirés par l'auteur (si la revue l'autorise) ********
            if (array_key_exists(Episciences_Review::SETTING_CAN_SPECIFY_UNWANTED_REVIEWERS, $settings) && $settings[Episciences_Review::SETTING_CAN_SPECIFY_UNWANTED_REVIEWERS]) {

                $form->addElement('multiTextSimple', 'unwantedReviewers', [
                    'label' => 'Je ne souhaite pas être relu par : ',
                    'display' => 'advanced'
                ]);
                $group[] = 'unwantedReviewers';

            }

            // Choix des rédacteurs par l'auteur (si la revue l'autorise)
            if (array_key_exists(Episciences_Review::SETTING_CAN_PICK_EDITOR, $settings) && $settings[Episciences_Review::SETTING_CAN_PICK_EDITOR] > 0) {
                // Récupération et tri des valeurs du select
                $options = [];

                $with = (
                    array_key_exists(Episciences_Review::SETTING_DO_NOT_ALLOW_EDITOR_IN_CHIEF_SELECTION, $settings) &&
                    $settings[Episciences_Review::SETTING_DO_NOT_ALLOW_EDITOR_IN_CHIEF_SELECTION]
                )
                    ? Episciences_Acl::ROLE_EDITOR :
                    [Episciences_Acl::ROLE_CHIEF_EDITOR, Episciences_Acl::ROLE_EDITOR];


                $users = Episciences_UsersManager::getUsersWithRoles($with);

                /* @var  $user Episciences_User */
                foreach ($users as $uid => $user) {
                    // Liste des rédacteurs et rédacteurs en chef (on filtre root, ainsi que le compte connecté)
                    // ET on filtre aussi les éditeurs qui ne sont pas disponibles
                    if ($uid !== 1 && $uid !== Episciences_Auth::getUid()
                        && Episciences_UsersManager::isEditorAvailable($uid, RVID)) {
                        $options[$uid] = $user->getFullName();
                    }
                }

                asort($options);

                // Select
                if ($options) {

                    $editorsElementType = 'multiselect';

                    $editorsAttribs = [
                        'label' => 'Je souhaite que mon article soit supervisé par : ',
                        'attribs' => ['multiple' => 'multiple'],
                        'multiOptions' => $options,
                        'required' => (int)$settings['canPickEditors'] > 1
                    ];

                    if ((int)$settings['canPickEditors'] === 3) {
                        $editorsElementType = 'select';
                        unset($editorsAttribs['attribs']);

                        // merge array and preserve keys
                        $options = array_replace(['0' => 'Sélectionnez un éditeur :'], $options);
                        $editorsAttribs['multiOptions'] = $options;
                    } else {
                        $info = "Maintenez la touche <mark>CTRL</mark> enfoncée et cliquez sur les éléments d'une liste pour les choisir. Cliquez sur tous les éléments que vous souhaitez sélectionner. Ils n'ont pas besoin d'être côte à côte. Cliquez à nouveau sur un élément pour le désélectionner. N'oubliez pas de maintenir la touche <mark>CTRL</mark> enfoncée.";
                        $editorsAttribs['description'] = $info;
                    }

                    $form->addElement($editorsElementType, 'suggestEditors', $editorsAttribs);

                }

                $group[] = 'suggestEditors';

                unset($options);
            }

        }

        // Author's comments and Cover Letter
        // Keep in sync with paper views where these roles have access to the comments and cover letter
        $coverLetterRequirement = $review->getCoverLetterRequirement();

        // Hidden field to pass cover letter requirement to JavaScript
        $form->addElement('hidden', 'cover_letter_requirement', [
            'value' => $coverLetterRequirement,
            'decorators' => ['ViewHelper']
        ]);

        $allowedToSeeCoverLetterTranslated = [];

        foreach ([Episciences_Acl::ROLE_CHIEF_EDITOR_PLURAL, Episciences_Acl::ROLE_EDITOR_PLURAL, Episciences_Acl::ROLE_REVIEWER_PLURAL] as $roleAllowedToSee) {
            $allowedToSeeCoverLetterTranslated[] = Zend_Registry::get('Zend_Translate')->translate($roleAllowedToSee);
        }

        $descriptionAllowedToSeeCoverLetterTranslated = Zend_Registry::get('Zend_Translate')->translate('Visible pour : ') . implode(', ', $allowedToSeeCoverLetterTranslated);

        // Comment field is always optional
        $optionalSuffix = '<br><em style="font-weight: normal;">' . Zend_Registry::get('Zend_Translate')->translate('(optional)') . '</em>';

        $commentElementOptions = [
            'label' => Zend_Registry::get('Zend_Translate')->translate('Commentaire') . $optionalSuffix,
            'rows' => 5,
            'description' => $descriptionAllowedToSeeCoverLetterTranslated,
            'validators' => [['StringLength', false, ['max' => MAX_INPUT_TEXTAREA]]]
        ];

        $form->addElement('textarea', self::COVER_LETTER_COMMENT_ELEMENT_NAME, $commentElementOptions);
        $group[] = self::COVER_LETTER_COMMENT_ELEMENT_NAME;

        // Cover letter file field (controlled by coverLetterRequirement setting)
        if ($coverLetterRequirement !== Episciences_Review::COVER_LETTER_REQUIREMENT_DISABLED) {
            $isRequired = $coverLetterRequirement === Episciences_Review::COVER_LETTER_REQUIREMENT_REQUIRED;
            $fileOptionalSuffix = $isRequired ? '' : $optionalSuffix;

            $extensions = ALLOWED_EXTENSIONS;
            $implode_extensions = implode(',', $extensions);
            $description = Episciences_Tools::buildAttachedFilesDescription($extensions, '.&nbsp;' . $descriptionAllowedToSeeCoverLetterTranslated);

            $fileElementOptions = [
                'label' => Zend_Registry::get('Zend_Translate')->translate("Lettre d'accompagnement") . $fileOptionalSuffix,
                'description' => $description,
                'valueDisabled' => true,
                'maxFileSize' => MAX_FILE_SIZE,
                'validators' => [
                    'Count' => [false, 1],
                    'Extension' => [false, $implode_extensions],
                    'Size' => [false, MAX_FILE_SIZE],
                    new Episciences_Form_Validate_MimeType()
                ]
            ];

            $form->addElement('file', self::COVER_LETTER_FILE_ELEMENT_NAME, $fileElementOptions);

            // Add required class to label when cover letter is required
            if ($isRequired) {
                $form->getElement(self::COVER_LETTER_FILE_ELEMENT_NAME)
                    ->getDecorator('label')
                    ->setOption('class', 'col-md-3 control-label required');
            }

            $group[] = self::COVER_LETTER_FILE_ELEMENT_NAME;
        }

        $form = self::addDdElement($form, $group);


        (new ChecklistFormBuilder(ChecklistProvider::create()))
            ->addElements($form, $group, RVID, Episciences_Tools::getLocale() ?? 'en');

        $form->addElement('button', 'searchAgain', [
            'label' => 'Annuler',
            'class' => 'btn btn-default',
            'decorators' => [
                ['ViewHelper', ['class' => 'form-control input']],
                ['HtmlTag', ['tag' => 'div', 'class' => "col-md-2 col-md-offset-3", 'style' => 'margin-top: 20px; margin-bottom: 20px']]
            ]
        ]);
        $group[] = 'searchAgain';


        $form->addElement('button', 'submitPaper', [
            'type' => 'submit',
            'label' => 'Proposer cet article',
            'disabled' => true,
            'aria-disabled' => true,
            'class' => 'btn btn-primary',
            'decorators' => [
                ['ViewHelper', ['class' => 'form-control input']],
                ['HtmlTag', ['tag' => 'div', 'class' => "col-md-4", 'style' => 'margin-top: 20px; margin-bottom: 20px']]
            ]
        ]);
        $group[] = 'submitPaper';


        self::addSubmitDocGroup($form, $group);


        return $form;
    }

    /**
     * Retourne le formulaire de réponse avec une version temporaire (réponse à une demande de modification)
     * @param Episciences_Comment|null $comment
     * @return Ccsd_Form
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Form_Exception
     */
    public static function getTmpVersionForm(Episciences_Comment $comment = null): \Ccsd_Form
    {
        $form = new Ccsd_Form;
        $form->setAttrib('enctype', 'multipart/form-data');
        $form->setAttrib('class', 'form-horizontal');
        Episciences_Csrf_Helper::addSessionTokenElement($form);

        if ($comment) {
            $docId = $comment->getDocid();
            $paper = Episciences_PapersManager::get($docId);
            $paperId = ($paper->getPaperid()) ?: $docId;
            $id = $comment->getPcid();
            $form->addElement('hidden', 'attachments_path_type_' . $id, [
                'id' => 'attachments_path_type_' . $id,
                'value' => 'tmp_attachments',
                'docId' => $docId,
                'paperId' => $paperId,
                'pcId' => $id
            ]);

        }

        // A temporary version is made of its files: see js/paper/tmp-version-file-required.js
        $form->setAttrib('data-file-required', '1');

        // attachments
        $form->setDecorators([[
            'ViewScript', [
                'viewScript' => '/paper/attachments.phtml'
            ]],
            $form->getDecorator('FormRequired'),
        ]);
        // comment
        $form->addElement('textarea', 'comment', ['label' => 'Commentaire', 'rows' => 5]);
        //copy co authors
        if ($comment) {
            $paper = Episciences_PapersManager::get($docId);
            if (!empty($paper->getCoAuthors())) {
                $form->addElement('checkbox', 'copy-co-author', array(
                    'label' => "Envoyer une copie de ce message aux co-auteur",
                    'decorators' => [
                        'ViewHelper',
                        ['Label', array('placement' => 'APPEND')],
                        ['HtmlTag', array('tag' => 'div', 'class' => 'col-md-9 col-md-offset-3')]
                    ],
                    'options' => ['uncheckedValue' => 0, 'checkedValue' => 1]
                ));
            }
        }
        return $form;
    }

    /**
     * save a temporary version of a paper
     * @deprecated Not called anymore: temporary versions are recorded by PaperController::savetmpversionAction(),
     *             with the files of the answer uploaded through FileController::uploadAction(). To be removed.
     * @param Episciences_Paper $paper
     * @return array
     * @throws Zend_Db_Adapter_Exception
     */
    public static function saveTmpVersion(Episciences_Paper $paper)
    {
        $result['code'] = 0;
        $result['docId'] = null;

        $paperId = $paper->getPaperid();
        if (!$paperId) {
            $paperId = $paper->getDocid();
        }

        // Enregistrement du fichier PDF
        $uploads = Episciences_Tools::uploadFiles(REVIEW_FILES_PATH . $paperId . '/tmp/');
        if ($uploads) {
            $file = array_shift($uploads);
        } else {
            $file = null;
        }

        // Préparation de l'insertion en BDD
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $values['PAPERID'] = $paperId;
        $values['RVID'] = $paper->getRvid();
        $values['VID'] = $paper->getVid();
        $values['UID'] = $paper->getUid();
        $values['STATUS'] = Episciences_Paper::STATUS_BEING_REVIEWED;
        $values['IDENTIFIER'] = $paperId . '/' . $file;
        $values['VERSION'] = (float)$paper->getVersion() + 0.01;
        $values['REPOID'] = 0;
        $values['WHEN'] = new Zend_Db_Expr('NOW()');

        // Modification de l'enregistrement XML
        $xml = $paper->getRecord();
        libxml_use_internal_errors(true);
        $record = simplexml_load_string($xml);
        libxml_clear_errors();
        $record->header->version = $values['VERSION'];
        $record->header->docURL = Episciences_Repositories::getDocUrl(0, $values['IDENTIFIER']);
        $record->header->paperURL = Episciences_Repositories::getPaperUrl(0, $values['IDENTIFIER']);
        $xml = $record->asXML();
        $values['RECORD'] = $xml;

        // Enregistrement en BDD des infos de la version temporaire
        if ($db->insert(T_PAPERS, $values)) {

            $result['code'] = 1;
            $result['message'] = "La version temporaire a bien été enregistrée";
            $result['docId'] = $db->lastInsertId();

            // Les versions précédentes deviennent obsolètes
            $values = ['STATUS' => Episciences_Paper::STATUS_OBSOLETE];
            $where = ['DOCID != ?' => $result['docId'], 'PAPERID = ?' => $paperId];
            $db->update(T_PAPERS, $values, $where);

        } else {
            $result['message'] = "La version temporaire n'a pas pu être enregistrée";
        }

        return $result;
    }

    /**
     * Retourne le formulaire permettant la soumission de la nouvelle version
     * @param Episciences_Paper $paper
     * @param array $settings
     * @return Ccsd_Form|null
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public static function getNewVersionForm(Episciences_Paper $paper, array $settings = []): ?Ccsd_Form
    {
        $translator = Zend_Registry::get('Zend_Translate');
        $defaults = self::fetchNewVersionFormDefaultValues($paper);

        $isNewVersionOf = array_key_exists('newVersionOf', $settings);

        try {
            $form = new Ccsd_Form();
            $form->setName('submit_doc');
            $form->setAttrib('class', 'form-horizontal');
            $form->getDecorator('FormRequired')->setOption('style', 'margin-top: 20px; margin-bottom: 20px;');
            $form->getDecorator('FormRequired')->setOption('id', 'form_required'); // (voir js/submit/function.js)


            $subform = new Ccsd_Form_SubForm();
            $placeholder = $translator->translate("Saisir l'identifiant du document");

            $isIdentifierCommonToAllVersions = $defaults['isIdentifierCommonToAllVersions'] ?? true; // The identifier field will be empty

            $docIdOptions = [
                'label' => 'Identifiant du document',
                'disabled' => true,
                'value' => $defaults['docId'],
                'placeholder' => $placeholder,
                'style' => 'width:33%;',
            ];

            if (!$isIdentifierCommonToAllVersions) {
                unset($docIdOptions['disabled']); // make it editable for entering the identifier
            }

            // Champ texte : identifiant du document
            $subform->addElement('text', 'docId', $docIdOptions);

            $subform->addElement('hidden', 'h_docId');

            $isRequiredVersion = Episciences_Repositories::isVersionRequired((int)$defaults['repoId']);

            if ($isRequiredVersion) {

                // Champ texte : version du document
                $subform->addElement('text', 'version', [
                        'label' => 'Version',
                        'description' => self::buildNewVersionDescription($defaults),
                        'value' => '',
                        'required' => true,
                        'style' => 'width:33%']
                );

            }

            $options = self::getRepositoriesLabels($settings);

            // Select: repositories
            $subform->addElement('select', 'repoId', [
                'label' => 'Archive',
                'disabled' => true,
                'multiOptions' => $options,
                'style' => 'width:33%;',
            ]);

            $subform->addElement('hidden', 'h_repoId');

            //To manage the search for a document when submitting a new version following a modification request
            if ($isNewVersionOf) {
                $subform->addElement('hidden', 'newVersionOf', ['value' => $settings['newVersionOf']]);

                // Submission of a new version following a request for changes to the temporary version
                if ($paper->isTmp()) {

                    //#git 259 : Leave the version field empty when submitting a new one (request: ask for the final version)

                    $tmp_defaults['repoId'] = $defaults['repoId'];
                    $tmp_defaults['h_repoId'] = $tmp_defaults['repoId'];
                    $tmp_defaults['h_docId'] = $defaults['docId'];

                    $subform->setDefaults($tmp_defaults);

                }
            }

            if ($paper->isContributorCanShareArXivPaperPwd()) {
                $subform = self::addPaperArxivPwdElement($subform, $paper->isRequiredPaperPwd());
            }


            // search button
            $subform->addElement('button', 'getPaper', [
                'label' => 'Rechercher',
                'class' => 'btn btn-default',
                'style' => 'width:33%',
                'decorators' => [
                    ['ViewHelper', ['class' => 'form-control input-sm']],
                    ['HtmlTag', ['tag' => 'div', 'class' => "col-md-9 col-md-offset-3"]]
                ]
            ]);

            $form->addSubForm($subform, 'search_doc');
            $form->getSubForm('search_doc')->setDecorators([
                'FormElements',
                [['wrapper2' => 'HtmlTag'], ['tag' => 'div', 'class' => 'panel-body']],
                [['wrapper1' => 'HtmlTag'], ['tag' => 'div', 'class' => 'panel panel-default', 'id' => 'searchForm']],
            ]);


            // Submission document form
            $group = [];
            $xml = new Zend_Form_Element_Hidden('xml');
            $xml->setDecorators(['ViewHelper']);
            $form->addElement($xml);
            $group[] = 'xml';
    
            $form->addElement('hidden', self::ENRICHMENT_ELEMENT_NAME,
                ['decorators' => [
                    'ViewHelper',
                ]]);

            // Author's comments and Cover Letter [new version]
            // Keep in sync with paper views where these roles have access to the comments and cover letter
            $review = Episciences_ReviewsManager::find(RVID);
            $review->loadSettings();
            $coverLetterRequirement = $review->getCoverLetterRequirement();

            // Hidden field to pass cover letter requirement to JavaScript
            $form->addElement('hidden', 'cover_letter_requirement', [
                'value' => $coverLetterRequirement,
                'decorators' => ['ViewHelper']
            ]);

            $allowedToSeeCoverLetterTranslated = [];
            foreach ([Episciences_Acl::ROLE_CHIEF_EDITOR_PLURAL, Episciences_Acl::ROLE_EDITOR_PLURAL, Episciences_Acl::ROLE_REVIEWER_PLURAL] as $roleAllowedToSee) {
                $allowedToSeeCoverLetterTranslated[] = Zend_Registry::get('Zend_Translate')->translate($roleAllowedToSee);
            }

            $descriptionAllowedToSeeCoverLetterTranslated = Zend_Registry::get('Zend_Translate')->translate('Visible pour : ') . implode(', ', $allowedToSeeCoverLetterTranslated);

            // Comment field is always optional
            $optionalSuffix = '<br><em style="font-weight: normal;">' . Zend_Registry::get('Zend_Translate')->translate('(optional)') . '</em>';

            $form->addElement('textarea', self::COVER_LETTER_COMMENT_ELEMENT_NAME, [
                'label' => Zend_Registry::get('Zend_Translate')->translate('Commentaire') . $optionalSuffix,
                'rows' => 5,
                'description' => $descriptionAllowedToSeeCoverLetterTranslated,
                'validators' => [[
                    'StringLength', false, ['max' => MAX_INPUT_TEXTAREA]
                ]]
            ]);
            $group[] = self::COVER_LETTER_COMMENT_ELEMENT_NAME;

            // Cover letter file field (controlled by coverLetterRequirement setting)
            if ($coverLetterRequirement !== Episciences_Review::COVER_LETTER_REQUIREMENT_DISABLED) {
                $isRequired = $coverLetterRequirement === Episciences_Review::COVER_LETTER_REQUIREMENT_REQUIRED;
                $fileOptionalSuffix = $isRequired ? '' : $optionalSuffix;

                $extensions = ALLOWED_EXTENSIONS;
                $implode_extensions = implode(',', $extensions);
                $description = Episciences_Tools::buildAttachedFilesDescription($extensions, '.&nbsp;' . $descriptionAllowedToSeeCoverLetterTranslated);
                $form->addElement('file', self::COVER_LETTER_FILE_ELEMENT_NAME, [
                    'label' => Zend_Registry::get('Zend_Translate')->translate("Lettre d'accompagnement") . $fileOptionalSuffix,
                    'description' => $description,
                    'valueDisabled' => true,
                    'maxFileSize' => MAX_FILE_SIZE,
                    'validators' => [
                        'Count' => [false, 1],
                        'Extension' => [false, $implode_extensions],
                        'Size' => [false, MAX_FILE_SIZE],
                        new Episciences_Form_Validate_MimeType()
                    ]
                ]);

                // Add required class to label when cover letter is required
                if ($isRequired) {
                    $form->getElement(self::COVER_LETTER_FILE_ELEMENT_NAME)
                        ->getDecorator('label')
                        ->setOption('class', 'col-md-3 control-label required');
                }

                $group[] = self::COVER_LETTER_FILE_ELEMENT_NAME;
            }

            if (isset($settings['dataType'])) {
                self::addDdElement($form, $group, $settings['dataType']);
            }

            (new ChecklistFormBuilder(ChecklistProvider::create()))
                ->addElements($form, $group, (int)$paper->getRvid(), Episciences_Tools::getLocale() ?? 'en');


            $form->addElement('button', 'submitPaper', [
                'type' => 'submit',
                'label' => 'Proposer cet article',
                'disabled' => true,
                'aria-disabled' => true,
                'class' => 'btn btn-primary',
                'decorators' => [
                    ['ViewHelper', ['class' => 'form-control input-sm']],
                    ['HtmlTag', ['tag' => 'div', 'class' => "col-md-3  col-md-offset-3", 'style' => 'margin-top: 20px; margin-bottom: 20px']]
                ]
            ]);
            $group[] = 'submitPaper';


            $form->addElement('button', 'searchAgain', [
                'label' => 'Annuler',
                'class' => 'btn btn-default',
                'decorators' => [
                    ['ViewHelper', ['class' => 'form-control input-sm']],
                    ['HtmlTag', ['tag' => 'div', 'class' => "col-md-3", 'style' => 'margin-top: 20px; margin-bottom: 20px']]
                ]
            ]);
            $group[] = 'searchAgain';

            self::addSubmitDocGroup($form, $group);

            if (isset($defaults['version'], $defaults['docId'], $defaults['repoId'])) {
                //#git 259 : Laisser le champ version vide quand on en soumet une nouvelle
                $defaults['version'] = '';
                $defaults['h_docId'] = $defaults['docId'];
                $defaults['h_repoId'] = $defaults['repoId'];
                $form->setDefaults($defaults);
            }

            return $form;

        } catch (Exception $e) {
            return null;
        }

    }

    /**
     * Build the (initially hidden) "submitDoc" display group shared by the submission and new version forms.
     * The hidden request token checked by the submission actions (see Episciences_Csrf_Helper) is added here,
     * so that no form using this group can omit it.
     *
     * @param Zend_Form $form
     * @param string[] $group Names of the elements of the submission display group
     * @throws Zend_Form_Exception
     */
    private static function addSubmitDocGroup(Zend_Form $form, array $group): void
    {
        $token = new Zend_Form_Element_Hidden(self::CSRF_TOKEN_ELEMENT_NAME);
        $token->setValue(Episciences_Csrf_Helper::getSessionToken());
        $token->setDecorators(['ViewHelper']);
        $form->addElement($token);
        $group[] = self::CSRF_TOKEN_ELEMENT_NAME;

        $form->addDisplayGroup($group, 'submitDoc');
        $form->getDisplayGroup('submitDoc')->setDecorators([
            'FormElements',
            [['wrapper2' => 'HtmlTag'], ['tag' => 'div', 'class' => 'panel-body']],
            [['wrapper1' => 'HtmlTag'], ['tag' => 'div', 'class' => 'panel panel-default', 'style' => 'display: none', 'id' => 'submitForm']]
        ]);
    }

    /**
     * @param $repoId
     * @param $id
     * @param float|null $version
     * @param int|null $latestObsoleteDocId
     * @param bool $manageNewVersionErrors Allow to ignore new version errors for imports
     * @param int|null $rvId
     * @param bool $isEpiNotify
     * @return array
     * @throws Zend_Exception
     */
    public static function getDoc(
        $repoId,
        &$id,
        ?float &$version = null,
        ?int $latestObsoleteDocId = null,
        bool $manageNewVersionErrors = true,
        ?int $rvId = null,
        bool $isEpiNotify = false
    ): array
    {
        if (defined('RVID') && !Ccsd_Tools::isFromCli()) {
            $rvId = RVID;
        }

        $isNewVersionOf = $latestObsoleteDocId !== null;
        $oldPaper = null;
        $result = [];
        $oai = null;
        $hookVersion = [];

        if ($isNewVersionOf) {
            // $latestObsoleteDocId comes straight from the request, so partialGet()
            // returns null for a stale docid or one belonging to another journal.
            // Leave $oldPaper null in that case: assertDateTimeVersion(),
            // assertVersion() and assertNewVersionConsistency() all treat that as
            // "nothing to compare against", and findExistingDocId() below still
            // locates the real latest version if there is one.
            $oldPaper = Episciences_PapersManager::partialGet((int)$latestObsoleteDocId, $rvId);

            if ($oldPaper?->isTmp()) {
                $previousVersions = $oldPaper->getPreviousVersions(false, false) ?? [];
                $oldPaper = $previousVersions[array_key_first($previousVersions)] ?? null;
            }

        }

        $id = self::cleanIdentifier($id, $repoId);

        if (self::isVersionSuffixedRepository($repoId)) {
            self::extractVersionSuffix($id, $version);
        }

        try {
            // Load hooks, version, identifier, paper
            $hookApiRecord = Episciences_Repositories::callHook('hookApiRecords', [
                'identifier' => $id,
                'repoId' => $repoId,
                'version' => $version
            ]);

            if (!empty($hookApiRecord)) {

                $parms = [
                    'identifier' => $id,
                    'repoId' => $repoId,
                    'response' => $hookApiRecord,
                ];

                // $oldPaper is null whenever $latestObsoleteDocId could not be
                // resolved above: addContext() takes a non-nullable paper, and the
                // TypeError it would raise is an Error, which the catch clauses
                // below do not intercept.
                if ($isNewVersionOf && $oldPaper) {
                    self::addContext($oldPaper, $parms);
                }

                $hookVersion = Episciences_Repositories::callHook('hookVersion', $parms);
            }

            if (isset($hookVersion['version'])) {
                $version = Episciences_Repositories_Common::normalizeVersion($hookVersion['version']);
            }

            //OAI identifier
            $identifier = Episciences_Repositories::getIdentifier($repoId, $id, $version !== null ? (int)$version : null);

            $result['record'] = self::loadRecord($hookApiRecord, $repoId, $identifier, $result, $oai, $id);

            // Some repositories (e.g. arXiv, HAL) accept line breaks in titles: store them on a single line
            if (is_string($result['record'])) {
                $result['record'] = TitleNormalizer::normalize($result['record']);
            }
            $result['hookVersion'] = $version;
            $result['hookId'] = $id;
            $result['hookRepoId'] = (int)$repoId;

            self::mergeEnrichmentsFromHook($hookApiRecord, $result);

            $paper = new Episciences_Paper([ // submission in progress
                'rvid' => $rvId,
                'version' => $version,
                'repoid' => $repoId,
                'identifier' => $id,
            ]);


            self::fillConceptAndUpdateInfo($paper, $hookApiRecord, $result);
            self::assertOpenAccessRight($repoId, $result['record']);

            // When you resubmit via "Submit an article", the verification of the existence of a paper will be done without the version number
            // In some cases, it will be possible to replace a previous version via the initial submission form

            if (!$isNewVersionOf) {
                $paper->setVersion(null);
            }

            $docId = self::findComparedDocId($paper, $isNewVersionOf ? $oldPaper : null, $result);

            if ($docId) {
                $oldPaper = Episciences_PapersManager::partialGet($docId, $rvId);
            }

            //the order in which functions are called is important
            self::assertDateTimeVersion($docId, $oldPaper, $result, $isNewVersionOf);
            $paper->setVersion($result['hookVersion']);
            self::assertNewVersionConsistency($oldPaper, $paper);
            self::assertVersion($docId, $oldPaper, $result, $isNewVersionOf);

            $result['status'] = $result['status'] ?? ($docId ? 2 : 1);

            if (($result['status'] === 2) && $manageNewVersionErrors) {

                $options = [
                    'version' => $result['hookVersion'],
                    'isNewVersionOf' => $isNewVersionOf,
                    'rvId' => $rvId,
                    'isEpiNotify' => $isEpiNotify,
                ];

                $result['newVerErrors'] = $oldPaper->manageNewVersionErrors($options);
            }


            // Repository-specific checks
            if (Episciences_Repositories::isFromHalRepository($repoId)) {
                self::assertHalSubmissionAllowed($result['record'], $id, $identifier, $oai);
            } elseif (Episciences_Repositories::isFromArxivRepository((int)$repoId)) {
                self::assertArxivRequestedVersion($result, $oai, $identifier, $version !== null ? (int)$version : null, $repoId, $id);
            }

            unset($result[self::FALLBACK_VERSIONS], $result[self::FALLBACK_LATEST_VERSION]);

        } catch (Ccsd_Error $e) {
            return self::buildCcsdErrorResult($e, $repoId);
        } catch (Exception $e) {
            return self::buildGenericErrorResult($e);
        }

        return $result;
    }

    /**
     * Docid of the paper the requested document is compared with, 0 when there is none.
     *
     * The form gives no version number for the repositories that version by date-time: looking for that number would
     * always find the first version. The new version is compared with the one it answers.
     *
     * @param Episciences_Paper|null $answeredPaper version answered by a new version, null for a first submission
     * @param array<string, mixed> $result
     */
    private static function findComparedDocId(Episciences_Paper $paper, ?Episciences_Paper $answeredPaper, array $result): int
    {
        if ($answeredPaper !== null && !empty($result[Episciences_Repositories_CryptologyePrint_Hooks::UPDATE_DATETIME])) {
            return (int)$answeredPaper->getDocid();
        }

        return $paper->findExistingDocId();
    }

    /**
     * Define the version based on the date/time and validation of the new submission
     *
     * Only applies to repositories that version by date-time rather than by an
     * OAI version number. They are identified by the UPDATE_DATETIME key, which
     * reaches $result from hookApiRecords() through fillConceptAndUpdateInfo():
     * absent for every other repository, so no further guard is needed.
     *
     * @param $docId
     * @param Episciences_Paper|null $previousPaper
     * @param array $result
     * @param bool $isNewVersion
     * @return void
     */

    private static function assertDateTimeVersion(&$docId, ?Episciences_Paper $previousPaper, array &$result, bool $isNewVersion): void
    {
        if (!$docId || !$previousPaper) {
            return;
        }

        $currentVersionDateTime = $result[Episciences_Repositories_CryptologyePrint_Hooks::UPDATE_DATETIME] ?? null;

        if (empty($currentVersionDateTime)) {
            return;
        }

        $previousPaperVersionDateTime = Episciences_Repositories_Common::getDateTimePattern($previousPaper->getIdentifier());

        if ($previousPaperVersionDateTime < $currentVersionDateTime) {

            if ($isNewVersion) {
                $docId = null; // validation
            } else {
                // Already submitted: the author may replace it. A new version requested by the journal is not a duplicate
                $result['status'] = 2;
            }

            $result['hookVersion'] = $previousPaper->getVersion() + 1;
        }
    }

    /**
     * @param $docId
     * @param Episciences_Paper|null $previousPaper
     * @param array $result
     * @param bool $isNewVersion
     * @return void
     */

    private static function assertVersion(&$docId, ?Episciences_Paper $previousPaper, array &$result, bool $isNewVersion): void
    {

        if (!$previousPaper) {
            return;
        }

        if (
            $isNewVersion &&
            $previousPaper->getVersion() < $result['hookVersion']) {
            $docId = null; // confirm check
            return;
        }

        $result['status'] = 2; // force error handling :  replace the current version if necessary

    }

    /**
     * Normalize / clean incoming identifier via hooks.
     */
    private static function cleanIdentifier(string $id, $repoId): string
    {
        $id = trim($id);

        if (Episciences_Repositories::isFromArxivRepository((int)$repoId)) {
            $id = self::stripArxivPrefix($id);
        }

        $hookCleanIdentifiers = Episciences_Repositories::callHook('hookCleanIdentifiers', [
            'id' => $id,
            'repoId' => $repoId,
        ]);

        if (!empty($hookCleanIdentifiers[Episciences_Repositories_Common::META_IDENTIFIER])) {
            return $hookCleanIdentifiers[Episciences_Repositories_Common::META_IDENTIFIER];
        }

        return $id;
    }

    /**
     * Remove the "arXiv:" prefix (any case) that authors often copy with the identifier,
     * e.g. "arXiv:2409.09809" -> "2409.09809". arXiv tolerates it, but the stored identifier must not carry it.
     */
    private static function stripArxivPrefix(string $id): string
    {
        return (string)preg_replace('/^[\s\x{00A0}]*arxiv[\s\x{00A0}]*:[\s\x{00A0}]*/iu', '', $id);
    }

    /**
     * HAL and arXiv identifiers may carry a version suffix (e.g. hal-01234567v4, 2310.02192v4).
     */
    private static function isVersionSuffixedRepository($repoId): bool
    {
        return Episciences_Repositories::isFromHalRepository((int)$repoId)
            || Episciences_Repositories::isFromArxivRepository((int)$repoId);
    }

    /**
     * Remove a trailing version suffix ("v4") from the identifier and use it as the document version.
     * The suffix takes precedence over the version field, as the submission form does client-side.
     * "v0" is not a valid version and is left untouched.
     */
    private static function extractVersionSuffix(string &$id, ?float &$version): void
    {
        if (preg_match('/^(.+?)v([1-9]\d*)$/', $id, $matches)) {
            $id = $matches[1];
            $version = Episciences_Repositories_Common::normalizeVersion($matches[2]);
        }
    }

    /**
     * Replace the creation of the OAI-PMH client (tests); null restores the default
     * @param null|callable(string): Episciences_Oai_Client $factory receives the base URL
     */
    public static function setOaiClientFactory(?callable $factory): void
    {
        self::$oaiClientFactory = $factory;
    }

    /**
     * Hooks of the OAI-PMH requests and of their fallback: arXiv only (Episciences_Repositories_ArXiv_SubmissionHooks)
     *
     * @param array<string, mixed> $hookParams with 'repoId'
     * @return array<string, mixed> empty for the other repositories
     */
    private static function callSubmissionHook(string $hookName, array $hookParams): array
    {
        if (!Episciences_Repositories::isFromArxivRepository((int)($hookParams['repoId'] ?? 0))) {
            return [];
        }

        return Episciences_Repositories_ArXiv_SubmissionHooks::$hookName($hookParams);
    }

    /**
     * OAI-PMH client of the repository, with the request options of the repository hook (attempts, timeouts)
     */
    private static function createOaiClient(string $baseUrl, ?string $repoId): Episciences_Oai_Client
    {
        $oai = self::$oaiClientFactory !== null
            ? (self::$oaiClientFactory)($baseUrl)
            : new Episciences_Oai_Client($baseUrl, 'xml');

        OaiAccess::configureClient($oai, (int)$repoId);

        return $oai;
    }

    /**
     * Record from the fallback source of the repository (DataCite for arXiv), when the OAI-PMH server is
     * unavailable.
     *
     * @param Ccsd_Error $oaiError failure of the OAI-PMH request
     * @return string the record
     * @throws Ccsd_Error $oaiError when there is no fallback or when the fallback fails too;
     *  ID_DOES_NOT_EXIST_CODE when the fallback source does not know the document
     */
    private static function loadFallbackRecord(Ccsd_Error $oaiError, ?string $repoId, string $id, array &$result): string
    {
        if (!Ccsd_Oai_Client::isTransientFailure($oaiError)) {
            throw $oaiError;
        }

        $logger = \Episciences\AppRegistry::getMonoLogger();

        try {
            $fallback = self::callSubmissionHook('hookFallbackRecord', ['repoId' => $repoId, 'identifier' => $id]);
        } catch (Ccsd_Error $fallbackError) {
            if ($fallbackError->getMessage() === Ccsd_Error::ID_DOES_NOT_EXIST_CODE) {
                throw $fallbackError;
            }
            $logger?->warning('Fallback record unavailable', [
                'repoId' => $repoId,
                'identifier' => $id,
                'error' => $fallbackError->getMessage(),
                'code' => $fallbackError->getCode(),
            ]);
            throw $oaiError;
        }

        if (empty($fallback['record']) || !is_string($fallback['record'])) {
            throw $oaiError;
        }

        $result[self::RECORD_SOURCE] = (string)($fallback['source'] ?? '');
        $result[self::FALLBACK_VERSIONS] = (array)($fallback['versions'] ?? []);
        $result[self::FALLBACK_LATEST_VERSION] = $fallback['latestVersion'] ?? null;

        $logger?->notice('Record loaded from the fallback source', [
            'repoId' => $repoId,
            'identifier' => $id,
            'source' => $result[self::RECORD_SOURCE],
            'oai_error' => $oaiError->getMessage(),
        ]);

        return $fallback['record'];
    }

    /**
     * Load record either from hookApiRecords or from OAI, or from the fallback source when OAI is unavailable.
     * @param string $id repository identifier of the document, without version
     * @throws Ccsd_Error
     * @throws Exception
     */
    private static function loadRecord(
        array                   $hookApiRecord,
        ?string                 $repoId,
        ?string                 $identifier,
        array                   &$result,
        ?Episciences_Oai_Client &$oai,
        string                  $id = ''
    )
    {
        if (!empty($hookApiRecord)) {

            if (isset($hookApiRecord['error'])) {
                throw new Ccsd_Error(Ccsd_Error::ID_DOES_NOT_EXIST_CODE);
            }

            if (!empty($hookApiRecord['record'])) {
                return $hookApiRecord['record'];
            }

        }

        $baseUrl = Episciences_Repositories::getBaseUrl($repoId);

        if ($baseUrl) {
            $oai = self::createOaiClient($baseUrl, $repoId);

            try {
                $record = $oai->getRecord($identifier);
            } catch (Ccsd_Error $oaiError) {
                $record = self::loadFallbackRecord($oaiError, $repoId, $id, $result);
                $oai = null; // the OAI-PMH server is unavailable: no other request to it
            }

            $cleanedRecord = Episciences_Repositories::callHook('hookCleanXMLRecordInput', [
                'record' => $record,
                'repoId' => (int)$repoId
            ]);

            if (isset($cleanedRecord['record'])) {
                $record = $cleanedRecord['record'];
            }

            $type = Episciences_Tools::xpath($record, '//dc:type');

            if (!empty($type)) {
                $result[Episciences_Repositories_Common::ENRICHMENT][Episciences_Repositories_Common::RESOURCE_TYPE_ENRICHMENT] = $type;
            }

            return $record;
        }


        return null;
    }

    /**
     * Merge enrichment data from hooks into result.
     */
    private static function mergeEnrichmentsFromHook(array $hookApiRecord, array &$result): void
    {
        if (empty($hookApiRecord)) {
            return;
        }

        if (isset($hookApiRecord[Episciences_Repositories_Common::ENRICHMENT])) {
            $result[Episciences_Repositories_Common::ENRICHMENT] =
                $hookApiRecord[Episciences_Repositories_Common::ENRICHMENT];
        }
    }

    /**
     * Set concept identifier and update datetime on the paper and result.
     */
    private static function fillConceptAndUpdateInfo(Episciences_Paper $paper, array $hookApiRecord, array &$result): void
    {
        if (empty($hookApiRecord)) {
            return;
        }

        $conceptIdentifier = $hookApiRecord[Episciences_Repositories_Common::CONCEPT_IDENTIFIER_KEY] ?? null;
        //The version of the document is inferred from datetime
        $update = $hookApiRecord[Episciences_Repositories_CryptologyePrint_Hooks::UPDATE_DATETIME] ?? null;

        if (!$conceptIdentifier) { // Extraction depuis la réponse
            $hookConceptIdentifier = Episciences_Repositories::callHook('hookConceptIdentifier', [
                'repoId' => $paper->getRepoid(),
                'response' => $hookApiRecord,
            ]);

            if (isset($hookConceptIdentifier[Episciences_Repositories_Common::CONCEPT_IDENTIFIER_KEY])) {
                $conceptIdentifier = $hookConceptIdentifier[Episciences_Repositories_Common::CONCEPT_IDENTIFIER_KEY];
            }
        }

        if ($conceptIdentifier) {
            $result[Episciences_Repositories_Common::CONCEPT_IDENTIFIER_KEY] = $paper->setConcept_identifier($conceptIdentifier)->getConcept_identifier();
        }

        if ($update) {
            $result[Episciences_Repositories_CryptologyePrint_Hooks::UPDATE_DATETIME] = $update;
        }
    }

    /**
     * HAL: check notice / embargo.
     * @param $record
     * @param string $id
     * @param string $identifier
     * @param Episciences_Oai_Client|null $oai
     * @return void
     * @throws Ccsd_Error
     * @throws Zend_Date_Exception
     * @throws Zend_Exception
     * @throws Exception
     */
    private static function assertHalSubmissionAllowed(
        $record,
        string $id,
        string $identifier,
        ?Episciences_Oai_Client $oai
    ): void
    {
        $isNotice = self::isHalNotice($record, $id, 'dc');
        if ($isNotice) {
            throw new Ccsd_Error('docIsNotice:');
        }

        if (!$oai) {
            return;
        }

        $embargoDate = self::extractEmbargoDate($oai->getRecord($identifier, 'oai_dcterms'));
        if ($embargoDate <= date('Y-m-d')) {
            return;
        }

        try {
            $translator = Ccsd_Tools::isFromCli() ? null : Zend_Registry::get('Zend_Translate');
        } catch (Zend_Exception $e) {
            Episciences_View_Helper_Log::log($e->getMessage());
            $translator = null;
        }

        if ('9999-12-31' === $embargoDate) {
            $displayDate = $translator ? $translator->translate('Jamais') : 'Never';
        } else {
            $displayDate = Episciences_View_Helper_Date::Date($embargoDate, Episciences_Tools::getLocale());
        }


        if (!$translator) {
            $error = "You can not submit this document; the file is not available; the end date of the embargo: {$displayDate}";
        } else {
            $error = $translator->translate(
                    "Vous ne pouvez pas soumettre ce document; le fichier est non disponible; fin d'embargo : "
                ) . '<strong>' . $displayDate . '</strong>';
        }

        throw new Ccsd_Error('docUnderEmbargo: ' . $error);
    }

    /**
     * arXiv: check that the requested version exists, from arXivRaw, or from the fallback source
     * (DataCite) when the record comes from it or when the arXivRaw request fails transiently.
     * @param string $id repository identifier of the document, without version
     * @throws Ccsd_Error
     * @throws Exception
     */
    private static function assertArxivRequestedVersion(
        array                   &$result,
        ?Episciences_Oai_Client $oai,
        ?string                 $identifier,
        ?int                    $version,
        ?string                 $repoId,
        string                  $id
    ): void
    {
        if (isset($result[self::RECORD_SOURCE])) {
            self::assertFallbackVersionExists($result, $version);
            return;
        }

        try {
            self::assertArxivVersionExists($oai, $identifier, $version);
        } catch (Ccsd_Error $versionError) {
            // arXivVersionDoesNotExist and the other non transient errors are rethrown
            self::loadFallbackVersions($versionError, $repoId, $id, $result);
            self::assertFallbackVersionExists($result, $version);
        }
    }

    /**
     * Versions of the document from the fallback source (DataCite for arXiv), when the version check
     * request to the OAI-PMH server fails transiently. The record itself comes from the repository:
     * RECORD_SOURCE is not set.
     *
     * Unlike loadFallbackRecord(), a document unknown to the fallback source is not reported as missing:
     * the repository has just served its record, the fallback source is only late.
     *
     * @param Ccsd_Error $oaiError failure of the version check request
     * @throws Ccsd_Error $oaiError when there is no fallback or when the fallback fails too
     */
    private static function loadFallbackVersions(Ccsd_Error $oaiError, ?string $repoId, string $id, array &$result): void
    {
        if (!Ccsd_Oai_Client::isTransientFailure($oaiError)) {
            throw $oaiError;
        }

        $logger = \Episciences\AppRegistry::getMonoLogger();

        try {
            $fallback = self::callSubmissionHook('hookFallbackRecord', ['repoId' => $repoId, 'identifier' => $id]);
        } catch (Ccsd_Error $fallbackError) {
            $logger?->warning('Fallback versions unavailable', [
                'repoId' => $repoId,
                'identifier' => $id,
                'error' => $fallbackError->getMessage(),
                'code' => $fallbackError->getCode(),
            ]);
            throw $oaiError;
        }

        if (!isset($fallback['versions'])) { // no fallback, or fallback switched off
            throw $oaiError;
        }

        $result[self::FALLBACK_VERSIONS] = (array)$fallback['versions'];
        $result[self::FALLBACK_LATEST_VERSION] = $fallback['latestVersion'] ?? null;

        $logger?->notice('Versions loaded from the fallback source', [
            'repoId' => $repoId,
            'identifier' => $id,
            'oai_error' => $oaiError->getMessage(),
        ]);
    }

    /**
     * arXiv: check that requested version exists.
     * @throws Exception
     */
    private static function assertArxivVersionExists(
        ?Episciences_Oai_Client $oai,
        ?string                 $identifier,
        ?int                    $version
    ): void
    {
        if (!$oai || $identifier === null || $version === null) {
            return;
        }

        // The fallback source answers when this request fails: no second attempt, to stay within the
        // time limit of the web server
        $oai->setMaxAttempts(1);
        $arXivRawRecord = $oai->getArXivRawRecord($identifier);
        $versionHistory = self::extractVersionsFromArXivRaw($arXivRawRecord);

        if (!in_array($version, $versionHistory, false)) {
            throw new Ccsd_Error('arXivVersionDoesNotExist:');
        }
    }

    /**
     * Check that the requested version exists, from the versions given by the fallback source.
     * A version just after the latest known one may be online already but not yet in the fallback
     * source (DataCite is updated a few hours after the arXiv announcement): the author is asked to try again.
     * @throws Ccsd_Error
     */
    private static function assertFallbackVersionExists(array $result, ?int $version): void
    {
        if ($version === null) {
            return;
        }

        $versions = array_map('intval', (array)($result[self::FALLBACK_VERSIONS] ?? []));

        if (in_array($version, $versions, true)) {
            return;
        }

        $latestVersion = $result[self::FALLBACK_LATEST_VERSION] ?? null;

        if ($latestVersion !== null && $version === (int)$latestVersion + 1) {
            throw new Ccsd_Error(Ccsd_Error::REPOSITORY_UNAVAILABLE_CODE);
        }

        throw new Ccsd_Error('arXivVersionDoesNotExist:');
    }

    /**
     *
     * @param Episciences_Paper|null $oldPaper
     * @param Episciences_Paper $submissionInProgress
     * @throws Ccsd_Error
     */
    private static function assertNewVersionConsistency(
        ?Episciences_Paper $oldPaper,
        Episciences_Paper  $submissionInProgress
    ): void
    {
        if (!$oldPaper) {
            return;
        }

        $conceptChanged = $submissionInProgress->getConcept_identifier() !== $oldPaper->getConcept_identifier();
        $noOldConcept = !$oldPaper->getConcept_identifier();
        $identifierChanged = $oldPaper->getIdentifier() !== $submissionInProgress->getIdentifier();

        if (
            $conceptChanged ||
            ($noOldConcept && $identifierChanged)
        ) {
            self::handleError();
        }
    }

    /**
     * Check open access right.
     * @throws Ccsd_Error
     */
    private static function assertOpenAccessRight(
        $repoId,
        $record
    ): void
    {
        $hookIsOpenAccessRight = Episciences_Repositories::callHook('hookIsOpenAccessRight', [
            'repoId' => $repoId,
            'record' => $record,
        ]);

        if (!array_key_exists('isOpenAccessRight', $hookIsOpenAccessRight)) {
            return;
        }

        if ($hookIsOpenAccessRight['isOpenAccessRight']) {
            return;
        }

        try {
            $translator = Ccsd_Tools::isFromCli() ? null : Zend_Registry::get('Zend_Translate');
        } catch (Zend_Exception $e) {
            Episciences_View_Helper_Log::log($e->getMessage());
            $translator = null;
        }

        if (!$translator) {
            $error = 'You can not submit this document as the files will not be made publicly available and sharing will be made possible only by the approval of depositor of the original file.';
        } else {
            $error = 'hookIsNotOpenAccessRight: ' .
                $translator->translate("Vous ne pouvez pas soumettre ce document car les fichiers ne seront pas mis à la disposition du public et le partage ne sera possible qu'avec l'approbation du déposant du fichier.");
        }

        throw new Ccsd_Error($error);
    }

    /**
     * Build result for Ccsd_Error (user facing).
     */
    private static function buildCcsdErrorResult(Ccsd_Error $e, $repoId): array
    {
        $result = ['status' => 0];

        $isFromCli = Ccsd_Tools::isFromCli();
        $parsedError = $e->parseError();
        // From the command line the message is only logged: plain text, without markup
        $mailToStr = $isFromCli
            ? EPISCIENCES_SUPPORT
            : sprintf('<a href="mailto:%s">%s</a>', EPISCIENCES_SUPPORT, EPISCIENCES_SUPPORT);

        try {
            $translator = $isFromCli ? null : Zend_Registry::get('Zend_Translate');
        } catch (Zend_Exception $registryException) {
            // Keep $e: the error to report is the original one, not the failed translator lookup
            Episciences_View_Helper_Log::log($registryException->getMessage());
            $translator = null;
        }

        $error = $translator ? $translator->translate($parsedError) : $parsedError;

        if ($isFromCli) {
            // Markup of the message itself only: the values inserted below are kept as they are
            $error = html_entity_decode(strip_tags($error), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        if (
            str_contains($e->getMessage(), Ccsd_Error::ID_DOES_NOT_EXIST_CODE) ||
            str_contains($e->getMessage(), Ccsd_Error::ARXIV_VERSION_DOES_NOT_EXIST_CODE)
        ) {
            $error = sprintf(
                $error,
                $mailToStr,
                Episciences_Repositories::getLabel($repoId),
                Episciences_Repositories::getIdentifierExemple($repoId)
            );
        } elseif (
            str_contains($e->getMessage(), Ccsd_Error::RECORD_WITHDRAWN_CODE) ||
            str_contains($e->getMessage(), Ccsd_Error::REPOSITORY_TIMEOUT_CODE) ||
            str_contains($e->getMessage(), Ccsd_Error::REPOSITORY_UNAVAILABLE_CODE)
        ) {
            $error = sprintf($error, Episciences_Repositories::getLabel($repoId), $mailToStr);
        } elseif (str_contains($parsedError, Ccsd_Error::DEFAULT_PREFIX_CODE)) {
            $error = sprintf(
                $error,
                $isFromCli ? $e->getMessage() : htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'),
                $mailToStr,
                Episciences_Repositories::getLabel($repoId),
                Episciences_Repositories::getIdentifierExemple($repoId)
            );
        }

        // On the web, the message is displayed under an "Error" heading (see public/js/submit/functions.js)
        $result['error'] = $error;

        return $result;
    }

    /**
     * Build result for generic Exception.
     */
    private static function buildGenericErrorResult(Exception $e): array
    {
        // HTML on the web, plain text from the command line
        $error = Ccsd_Tools::isFromCli() ? $e->getMessage() : htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');

        return ['status' => 0, 'error' => $error];
    }


    /**
     * @param Episciences_Paper $paper
     * @param array<string, list<array{value: string, relation?: string}>> $datasets
     *        values per type, each with the relation type it was found with
     * @return int
     * @throws Zend_Db_Exception
     */
    public static function forceAddingDatasets(Episciences_Paper $paper, array $datasets = []): int
    {
        if (empty($datasets)) {
            return 0;
        }

        $data = [];
        $tmpData['doc_id'] = $paper->getDocid();
        $tmpData['source_id'] = $paper->getRepoid();

        foreach ($datasets as $code => $dataset) {

            if (!array_key_exists($code, Episciences_Paper_Dataset::$_datasetsLabel)) {
                $code = Episciences_Paper_Dataset::UNDEFINED_CODE;
            }

            $tmpData['code'] = $code;
            $tmpData['name'] = Episciences_Paper_Dataset::$_datasetsLabel[$code];
            $tmpData['link'] = Episciences_Paper_Dataset::$_datasetsLink[$code] ?? Episciences_Paper_Dataset::URL_CODE;

            foreach ($dataset as $value) {
                $tmpData['relationship'] = $value['relation'] ?? Episciences_Paper_DatasetsManager::RELATION_TYPE_SOFTWARE;
                $tmpData['value'] = $value['value'];
                $data[] = $tmpData;
            }
        }
        return Episciences_Paper_DatasetsManager::insertOrFail($data);
    }

    /**
     * @param array $data
     * @param int|null $paperId
     * @param int|null $vid
     * @param int|null $sid
     * @return array
     * @throws InvalidArgumentExceptionAlias
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     */

    public function saveDoc(array $data, ?int $paperId = null, ?int $vid = null, ?int $sid = null): array
    {
        $enrichment = self::parseEnrichment($data);
        $paperData = $this->buildValuesToPopulatePaper($data, $paperId, $vid, $sid);

        if ($this->paperAlreadyExists($paperData)) {
            $this->handlePaperExistsError();
            return $this->errorResult();
        }

        $paper = $this->createPaperInstance($paperData);
        $paper->setWhen();

        if (!$paper->save()) {
            $this->handleSaveError();
            return $this->errorResult();
        }

        return $this->completeSaveProcess($paper, $data, $enrichment);
    }

    /**
     * Decodes the submitted repository enrichment (h_enrichment) of an initial submission or of a new version.
     * The field is client controlled: anything but a JSON object is ignored.
     *
     * @param array<string, mixed> $data submitted values
     * @return array<string, mixed>
     */
    public static function parseEnrichment(array $data): array
    {
        if (!isset($data[self::ENRICHMENT_ELEMENT_NAME]) || !is_string($data[self::ENRICHMENT_ELEMENT_NAME]) || $data[self::ENRICHMENT_ELEMENT_NAME] === '') {
            return [];
        }

        try {
            $enrichment = json_decode($data[self::ENRICHMENT_ELEMENT_NAME], true, 512, JSON_THROW_ON_ERROR);
            // Valid JSON can still be a scalar
            if (!is_array($enrichment)) {
                return [];
            }
            if (isset($enrichment['type']) && $enrichment['type'] === Episciences_Paper::TEXT_TYPE_TITLE) {
                $enrichment['type'] = Episciences_Paper::DEFAULT_TYPE_TITLE;
            }
            // The files hooks load the files from the repository (see processRepositoryHooks())
            unset($enrichment[Episciences_Repositories_Common::FILES]);
            return $enrichment;
        } catch (Exception $e) {
            trigger_error($e->getMessage());
            return [];
        }
    }

    /**
     * @param array $paperData
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */

    private function paperAlreadyExists(array $paperData): bool
    {
        $paper = $this->createPaperInstance($paperData);
        return $paper->alreadyExists();
    }

    /**
     * @param array $paperData
     * @return Episciences_Paper|DataSet
     * @throws Zend_Db_Statement_Exception
     */

    private function createPaperInstance(array $paperData): Episciences_Paper|DataSet
    {
        return Episciences_Repositories::isDataverse($paperData['REPOID'])
            ? new DataSet($paperData)
            : new Episciences_Paper($paperData);
    }

    /**
     * @return void
     * @throws Zend_Exception
     */

    private function handlePaperExistsError(): void
    {
        $translator = Zend_Registry::get('Zend_Translate');
        $message = '<strong>' . $translator->translate("L'article que vous tentez d'envoyer existe déjà.") . '</strong>';

        $messenger = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        $messenger->setNamespace('error')->addMessage($message);

        $redirector = Zend_Controller_Action_HelperBroker::getStaticHelper('redirector');
        $redirector->gotoUrl('submit');
    }

    /**
     * @return void
     * @throws Zend_Exception
     */

    private function handleSaveError(): void
    {
        $translator = Zend_Registry::get('Zend_Translate');
        $message = '<strong>' . $translator->translate("Une erreur s'est produite pendant l'enregistrement de votre article.") . '</strong>';

        $messenger = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        $messenger->setNamespace('error')->addMessage($message);

        $redirector = Zend_Controller_Action_HelperBroker::getStaticHelper('redirector');
        $redirector->gotoUrl('submit');
    }

    /**
     * @return array
     */

    private function errorResult(): array
    {
        return ['code' => 0, 'message' => ''];
    }

    /**
     * @param Episciences_Paper|DataSet $paper
     * @param array $data
     * @param array $enrichment
     * @return array
     * @throws InvalidArgumentExceptionAlias
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */

    private function completeSaveProcess(Episciences_Paper|DataSet $paper, array $data, array $enrichment): array
    {
        $result = ['code' => 1, 'message' => '', 'docId' => (int)$paper->getDocid()];

        $this->initializePaperAfterSave($paper, Ccsd_Tools::ifsetor($data['can_replace'], false));
        $this->processCoverLetterAndDataDescriptor($paper, $data);
        $this->saveAllAuthorSuggestions($data, $result);

        // The paper is saved: a failure to delete the data it replaces is reported, not thrown.
        // Run before the notifications, so that a failed e-mail does not leave the replaced version behind
        $cleanedUp = self::runPostSaveStep(
            'cleanupOldData',
            $paper,
            fn() => $this->cleanupOldData($paper, $data)
        );

        $recipients = $this->handleNotifications($paper, $data);
        $this->sendNotifications($paper, $recipients, $data);
        $this->logPaperAction($paper, $data);

        // Enrichments

        $authorsStored = true;
        if (!isset($enrichment[Episciences_Repositories_Common::CONTRIB_ENRICHMENT])) {
            // Without contributors in the enrichment (stored by processSavedPaper()), the authors are taken from
            // the paper metadata: a new version updates the stored authors (ORCID and affiliations kept)
            $authorsStored = self::runPostSaveStep(
                'syncAuthorsFromPaper',
                $paper,
                static fn() => Episciences_Paper_Authors_Repository::syncFromPaperOrFail($paper)
            );
        }

        // Not short-circuited: the rest of the processing runs even when the authors could not be stored
        if (!self::processSavedPaper($paper, $enrichment) || !$authorsStored || !$cleanedUp) {
            // The paper is saved: the author is told, the controller shows POST_SAVE_FAILURE_MESSAGE
            $result[self::RESULT_POST_SAVE_FAILURE] = true;
        }

        $result['message'] = '<strong>' . $this->translate('Votre article a bien été enregistré.') . '</strong>';
        return $result;
    }

    /**
     * @param Episciences_Paper|DataSet $paper
     * @param bool $canReplace
     * @return void
     * @throws InvalidArgumentExceptionAlias
     * @throws Zend_Db_Adapter_Exception
     */

    private function initializePaperAfterSave(Episciences_Paper|DataSet $paper, bool $canReplace): void
    {
        if (!$canReplace && !$paper->getPaperid()) {
            $paper->setPaperid($paper->getDocid());
            $paper->save();
        }

        $user = Episciences_Auth::getUser();
        $user->addRole(Episciences_Acl::ROLE_AUTHOR);
    }

    /**
     * @param Episciences_Paper|DataSet $paper
     * @param array $data
     * @return void
     * @throws Zend_Db_Adapter_Exception
     */

    private function logPaperAction(Episciences_Paper|DataSet $paper, array $data): void
    {
        $canReplace = (bool)Ccsd_Tools::ifsetor($data['can_replace'], false);

        if (!$canReplace) {
            $paper->log(
                Episciences_Paper_Logger::CODE_STATUS,
                Episciences_Auth::getUid(),
                ['status' => Episciences_Paper::STATUS_SUBMITTED]
            );
        } else {
            $paper->log(
                Episciences_Paper_Logger::CODE_PAPER_UPDATED,
                Episciences_Auth::getUid(),
                [
                    'user' => Episciences_Auth::getUser()->toArray(),
                    'version' => [
                        'old' => (int)Ccsd_Tools::ifsetor($data['old_version'], 1),
                        'new' => $paper->getVersion()
                    ]
                ]
            );
        }
    }

    /**
     * @param Episciences_Paper|DataSet $paper
     * @param array<string, mixed> $data
     * @return void
     */

    private function cleanupOldData(Episciences_Paper|DataSet $paper, array $data): void
    {
        if (!Ccsd_Tools::ifsetor($data['can_replace'], false)) {
            return;
        }

        $oldDocId = (int)Ccsd_Tools::ifsetor($data['old_docid'], 0);

        // Only a paper replaced in place gets new files and datasets: a paper kept as a row of its own keeps them
        if ($oldDocId !== (int)$paper->getDocid()) {
            return;
        }

        // The backup copy of the main document is keyed on the DOCID: it holds the replaced version.
        // First, as it never throws: a failed database deletion below does not leave it behind
        Episciences_Paper_DocumentBackup::deleteForPaper($oldDocId, (int)$paper->getRvid());

        Episciences_Paper_DatasetsManager::deleteByDocIdAndRepoId($oldDocId, $paper->getRepoid());
        Episciences_Paper_FilesManager::deleteByDocId($oldDocId);
    }

    /**
     * Processing of a saved paper, shared by an initial submission and a new version (PaperController):
     * repository hooks, submitted enrichment, authors from the HAL TEI, then PAPERS.DOCUMENT rebuilt.
     * The paper is already saved and notified: a failed step is reported as a warning and
     * does not stop the following ones.
     *
     * @param Episciences_Paper|DataSet $paper
     * @param array<string, mixed> $enrichment decoded h_enrichment (see parseEnrichment())
     * @return bool false when a step failed: the files, the linked data or the enrichment of the paper may be missing
     */
    public static function processSavedPaper(Episciences_Paper|DataSet $paper, array $enrichment): bool
    {
        $repositoryProcessed = self::processRepositoryHooks($paper);

        $steps = [
            'enrichmentProcess' => static fn() => self::storeEnrichmentOrFail($paper, $enrichment),
        ];

        if (Episciences_Repositories::isFromHalRepository((int)$paper->getRepoid())) {
            $steps['enrichAffiOrcidFromTeiHalInDB'] = static fn() => Episciences_Paper_AuthorsManager::enrichAffiOrcidFromTeiHalInDB(
                (int)$paper->getRepoid(),
                (int)$paper->getPaperid(),
                (string)$paper->getIdentifier(),
                (int)$paper->getVersion()
            );
        }

        $failedSteps = [];
        self::runPostSaveSteps($paper, $steps, $failedSteps);

        self::refreshJsonDocument($paper);

        return $repositoryProcessed && $failedSteps === [];
    }

    /**
     * PAPERS.DOCUMENT is built when the paper is inserted, before the data stored since then
     * (files, linked data, authors, enrichment, license): rebuilt so that the API serves them.
     * A new version also gets its own docid, date and previous versions: until its insertion, it is a clone of
     * the previous version.
     * A failure is only reported: the author cannot act on it, and the next save of the paper rebuilds the document.
     *
     * @param Episciences_Paper|DataSet $paper
     */
    public static function refreshJsonDocument(Episciences_Paper|DataSet $paper): void
    {
        $refresher = self::$jsonDocumentRefresher ?? Episciences_PapersManager::updateJsonDocumentData(...);

        self::runPostSaveStep('refreshJsonDocument', $paper, static function () use ($paper, $refresher): void {
            if (!$refresher((int)$paper->getDocid())) {
                throw new RuntimeException('PAPERS.DOCUMENT not rebuilt');
            }
        });
    }

    /**
     * @param (callable(int): bool)|null $refresher rebuilds PAPERS.DOCUMENT of a docid;
     *                                              null: Episciences_PapersManager::updateJsonDocumentData()
     */
    public static function setJsonDocumentRefresher(?callable $refresher): void
    {
        self::$jsonDocumentRefresher = $refresher;
    }

    /**
     * Repository processing of a saved paper: files, linked data, then HAL datasets / SWHID.
     * The files are loaded from the repository; the HAL datasets are read from the TEI of the paper
     * version, served by the OAI-PMH server of its repository.
     *
     * @param Episciences_Paper|DataSet $paper
     * @return bool false when a step failed: the files or the linked data of the paper may be missing
     *              (a failure to read the HAL TEI is only reported, see datasetsProcessing())
     */
    public static function processRepositoryHooks(Episciences_Paper|DataSet $paper): bool
    {
        $repoId = (int)$paper->getRepoid();
        $hookParams = [
            'repoId' => $paper->getRepoid(),
            'identifier' => $paper->getIdentifier(),
            'docId' => $paper->getDocid(),
            'version' => $paper->getVersion()
        ];

        $filesResult = [];
        $recordNotLoaded = false;

        $steps = [
            'hookFilesProcessing' => static function () use ($hookParams, &$filesResult, &$recordNotLoaded): void {
                try {
                    $filesResult = Episciences_Repositories::callHook('hookFilesProcessing', $hookParams);
                } catch (Ccsd_Error|GuzzleException $e) {
                    // The repository record could not be loaded (repository failure, timeout)
                    $recordNotLoaded = true;
                    throw $e;
                }
            },
            'hookLinkedDataProcessing' => static function () use ($hookParams, $repoId, &$filesResult, &$recordNotLoaded): void {
                if ($recordNotLoaded && in_array((string)$repoId, self::FILES_AND_LINKED_DATA_SHARED_RECORD_REPOSITORIES, true)) {
                    // The same record: not requested again, the author would wait for the same failure twice
                    throw new RuntimeException('Not requested again: the repository record could not be loaded for the files');
                }

                // The repository record the files hook loaded, if any: the linked data hook does not load it again.
                // Only this record, not the whole result of the files hook (its own parameters)
                $linkedDataHookParams = !empty($filesResult['response']) && is_array($filesResult['response'])
                    ? array_merge($hookParams, ['response' => $filesResult['response']])
                    : $hookParams;

                Episciences_Repositories::callHook('hookLinkedDataProcessing', $linkedDataHookParams);
            },
        ];

        // HAL linked data: the TEI is read from the OAI-PMH server of the repository, not from its API
        if (
            !Episciences_Repositories::handlesOwnEnrichment($repoId) &&
            Episciences_Repositories::isFromHalRepository($repoId)
        ) {
            // datasetsProcessing() only handles the HTTP errors, not the database ones
            $steps['datasetsProcessing'] = static fn() => self::datasetsProcessing($paper);
        }

        $failedSteps = [];
        self::runPostSaveSteps($paper, $steps, $failedSteps);

        return $failedSteps === [];
    }

    /**
     * Runs the steps of the processing that follows the save of a paper, or the update of its record
     * (Episciences_PapersManager::updateRecordData()), in order: a failed step is reported (see runPostSaveStep())
     * and does not stop the following ones.
     *
     * @param Episciences_Paper|DataSet $paper
     * @param array<string, callable(): mixed> $steps step name => step; an int result is its number of affected rows
     * @param list<string> $failedSteps receives the names of the steps that failed
     * @param-out list<string> $failedSteps
     * @return int number of rows affected by the steps
     */
    public static function runPostSaveSteps(Episciences_Paper|DataSet $paper, array $steps, array &$failedSteps): int
    {
        $affectedRows = 0;

        foreach ($steps as $step => $run) {
            $succeeded = self::runPostSaveStep(
                $step,
                $paper,
                static function () use ($run, &$affectedRows): void {
                    try {
                        $result = $run();
                    } catch (PartiallyStoredException $e) {
                        // The other data (linked data, enrichment) were stored: counted, then the failure is reported
                        $affectedRows += $e->getAffectedRows();
                        throw $e;
                    }

                    if (is_int($result)) {
                        $affectedRows += $result;
                    }
                }
            );

            if (!$succeeded) {
                $failedSteps[] = $step;
            }
        }

        return $affectedRows;
    }

    /**
     * Runs a step of the processing that follows the save of a paper, or the update of its record
     * (Episciences_PapersManager::updateRecordData()): a failure is reported as a warning
     * (with the paper and the step, to re-run its enrichment) instead of stopping the rest of the processing.
     * Throwable: a step can also fail with a TypeError on an unexpected payload (repository or submitted enrichment);
     * the exception class is reported so that a programming error stays distinguishable from a repository failure.
     *
     * @param string $step name reported with the failure
     * @param Episciences_Paper|DataSet $paper
     * @param callable(): mixed $run
     * @return bool false when the step failed
     */
    public static function runPostSaveStep(string $step, Episciences_Paper|DataSet $paper, callable $run): bool
    {
        try {
            $run();
        } catch (Throwable $e) {
            trigger_error(
                sprintf(
                    'Post-save step %s failed for docid %s (repository %s): %s: %s',
                    $step,
                    $paper->getDocid(),
                    $paper->getRepoid(),
                    $e::class,
                    $e->getMessage()
                ),
                E_USER_WARNING
            );
            return false;
        }

        return true;
    }

    /**
     * @param Episciences_Paper|DataSet $paper
     * @param array $data
     * @return array|Episciences_Editor[]
     * @throws Zend_Db_Statement_Exception
     */

    private function handleNotifications(Episciences_Paper|DataSet $paper, array $data): array
    {
        $canReplace = (bool)Ccsd_Tools::ifsetor($data['can_replace'], false);

        if (!$canReplace) {
            $suggestedEditors = $this->getSuggestedEditorsFromPost($data);
            return $this->assignEditors($paper, $suggestedEditors, $data[self::POSTED_SECTION_KEY] ?? null, $data[self::POSTED_VOLUME_KEY] ?? null);
        }

        return $paper->getEditors(true, true);
    }

    /**
     * @param Episciences_Paper|DataSet $paper
     * @param array $recipients
     * @param array $data
     * @return void
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */

    private function sendNotifications(Episciences_Paper|DataSet $paper, array $recipients, array $data): void
    {

        // Message de confirmation
        // Avant l'envoi des mails, pour éviter conflit avec les traductions du template
        // ?? je ne comprends pas où est le Pb de conflit ??
        // Envoi des mails (soumission d'un nouvel article) OU sa mise à jour //

        $authorTemplateKy = Episciences_Mail_TemplatesManager::TYPE_PAPER_SUBMISSION_AUTHOR_COPY;

        $oldDocId = (int)Ccsd_Tools::ifsetor($data['old_docid'], 0);
        $oldStatus = (int)Ccsd_Tools::ifsetor($data['old_paper_status'], 0);
        $canReplace = (bool)Ccsd_Tools::ifsetor($data['can_replace'], false);

        Episciences_Review::checkReviewNotifications($recipients, self::isStrictNotification($canReplace, $recipients));
        $recipients = self::filterConflictRecipients($recipients, $paper);
        unset($recipients[$paper->getUid()]);

        if ($canReplace) {
            $authorTemplateKy = Episciences_Mail_TemplatesManager::TYPE_PAPER_SUBMISSION_UPDATED_AUTHOR_COPY;
        }

        $commonTags = [
            Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocId(),
            Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
            Episciences_Mail_Tags::TAG_CONTRIBUTOR_FULL_NAME => Episciences_Auth::getUser()->getFullName()
        ];

        $author = Episciences_Auth::getUser();
        $aLocale = $author->getLangueid();

        $view = Zend_Layout::getMvcInstance()->getView();

        $paperUrl = $view->url([
            'controller' => 'paper',
            'action' => 'view',
            'id' => $paper->getDocid()]);

        // Use the trusted APPLICATION_URL instead of $_SERVER['SERVER_NAME'] to prevent Host Header Injection in mail links.
        $paperUrl = rtrim(APPLICATION_URL, '/') . '/' . ltrim($paperUrl, '/');

        $authorTags = $commonTags + [
                Episciences_Mail_Tags::TAG_PAPER_URL => $paperUrl, // lien vers l'article
                Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($aLocale, true),
                Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($aLocale)
            ];


        // Mail à l'auteur
        Episciences_Mail_Send::sendMailFromReview($author, $authorTemplateKy, $authorTags, $paper, null, [], false, $paper->getCoAuthors());

        // The author acknowledgment must not depend on the editorial committee being notifiable
        if (!empty($recipients)) {
            self::notifyManagers($paper, $recipients, $oldDocId, $oldStatus, $commonTags, $canReplace);
        }
    }

    /**
     * Removes the recipients who declared a conflict of interest on a new paper (web and inbox submissions).
     * Reads the settings of the current journal from the 'reviewSettings' registry entry.
     * @param array $recipients
     * @param Episciences_Paper|DataSet $paper
     * @return array
     * @throws Zend_Exception
     */

    public static function filterConflictRecipients(array $recipients, Episciences_Paper|DataSet $paper): array
    {
        $journalSettings = Zend_Registry::get('reviewSettings');
        $isCoiEnabled = isset($journalSettings[Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED])
            && (int)$journalSettings[Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED] === 1;

        if (!$isCoiEnabled) {
            return $recipients;
        }

        $conflictUids = Episciences_Paper_ConflictsManager::fetchSelectedCol(
            'by',
            ['answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'], 'paper_id' => $paper->getPaperid()]
        );

        return self::removeConflictingRecipients($recipients, $conflictUids);
    }

    /**
     * @param array<int, mixed> $recipients recipients indexed by UID
     * @param array<int, int|string> $conflictUids list of UIDs having declared a conflict of interest
     * @return array<int, mixed>
     */
    private static function removeConflictingRecipients(array $recipients, array $conflictUids): array
    {
        // fetchCol() returns a list: UIDs are values, not keys
        return array_diff_key($recipients, array_flip(array_map('intval', $conflictUids)));
    }

    /**
     * @param string $message
     * @return string
     * @throws Zend_Exception
     */

    private function translate(string $message): string
    {
        $translator = Zend_Registry::get('Zend_Translate');
        return $translator->translate($message);
    }


    /**
     * Assigne automatiquement les rédacteurs à un article (git #43), selon les paramètres de la revue
     * @param Episciences_Paper $paper
     * @param array $suggestEditors : editeurs suggérés par l'auteur,
     * @param int|string|null $sid : l'ID de la rubrique; Null par defaut
     * @param int|string|null $vid : l'ID du volume; Null par defaut
     * @return array : les Editeurs assignés à l'articles
     * @throws Zend_Db_Statement_Exception
     */
    private function assignEditors(Episciences_Paper $paper, array $suggestEditors = [], int|string|null $sid = null, int|string|null $vid = null): array
    {
        /** @var Episciences_Review $review */
        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();

        $autoAssignation = (array)$review->getSetting(Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT);
        $editors = [];

        // Suggested editors by the author
        if ($this->canAutoAssign($autoAssignation, Episciences_Review::SETTING_SYSTEM_CAN_ASSIGN_SUGGEST_EDITORS)) {
            $editors = $this->findSuggestEditors($suggestEditors);
        }

        // Section editors
        if ($sid && $this->canAutoAssign($autoAssignation, Episciences_Review::SETTING_SYSTEM_CAN_ASSIGN_SECTION_EDITORS)) {
            $section = Episciences_SectionsManager::find($sid);
            $sectionEditors = $section instanceof Episciences_Section ? $section->getEditors() : [];
            self::addIfNotExists($sectionEditors, $editors, Episciences_Editor::TAG_SECTION_EDITOR);
        }

        // Volume editors
        if ($vid) {
            $volumeEditors = $this->getVolumeEditors($vid, $review);
            self::addIfNotExists($volumeEditors, $editors, Episciences_Editor::TAG_VOLUME_EDITOR);
        }

        // Chief editors
        if ($this->canAutoAssign($autoAssignation, Episciences_Review::SETTING_SYSTEM_CAN_ASSIGN_CHIEF_EDITORS)) {
            $chiefEditors = $review::getChiefEditors();
            self::addIfNotExists($chiefEditors, $editors, Episciences_Editor::TAG_CHIEF_EDITOR);
        }

        // Remove article author if included
        unset($editors[$paper->getUid()]);

        // Only the editors actually assigned are notified as such
        return $this->saveEditorAssignments($paper, $editors);
    }

    /**
     * Check if a given auto-assign permission is enabled.
     */
    private function canAutoAssign(array $autoAssignation, string $setting): bool
    {
        return in_array($setting, $autoAssignation, true);
    }

    /**
     * Whether only the roles checked in the journal notification settings are added to the recipients.
     * A new paper keeps the github#508 fallback (everyone when no role is checked), even with editors assigned
     * automatically; an updated paper only notifies its editors and the checked roles.
     */
    public static function isStrictNotification(bool $isUpdate, array $recipients): bool
    {
        return $isUpdate && !empty($recipients);
    }

    /**
     * Save and log editor assignments.
     * @return Episciences_Editor[] the editors actually assigned, with the keys of $editors
     */
    private function saveEditorAssignments(Episciences_Paper $paper, array $editors): array
    {
        $assigned = [];

        foreach ($editors as $key => $editor) {
            $assignment = new Episciences_User_Assignment([
                'rvid' => RVID,
                'item' => Episciences_User_Assignment::ITEM_PAPER,
                'itemid' => $paper->getDocid(),
                'uid' => $editor->getUid(),
                'roleid' => Episciences_User_Assignment::ROLE_EDITOR,
                'status' => Episciences_User_Assignment::STATUS_ACTIVE, // TODO: consider inviting instead
            ]);

            if (!$assignment->save()) {
                error_log(sprintf('Failed to save the assignment of editor UID = %s to DOCID = %s', $editor->getUid(), $paper->getDocid()));
                continue;
            }

            $assigned[$key] = $editor;

            $paper->log(
                Episciences_Paper_Logger::CODE_EDITOR_ASSIGNMENT,
                null,
                ['aid' => $assignment->getId(), 'user' => $editor->toArray()]
            );
        }

        return $assigned;
    }

    /**
     * retourne les rédacteurs assignés à un volume, selon les paramètres de la revue
     * @param $vid
     * @param Episciences_Review $review
     * @return array
     * @throws Zend_Db_Statement_Exception
     */

    private function getVolumeEditors($vid, Episciences_Review $review): array
    {
        /** @var bool|Episciences_Volume $volume */
        $volume = Episciences_VolumesManager::find($vid);
        if (!$volume) {
            return [];
        }

        $volume->loadSettings();

        $autoAssignation = (array)$review->getSetting(Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT);
        $isSpecialIssue = (bool)$volume->getSetting(Episciences_Volume::SETTING_SPECIAL_ISSUE);

        $canAssignSpecial = $this->canAutoAssign(
            $autoAssignation,
            Episciences_Review::SETTING_SYSTEM_CAN_ASSIGN_SPECIAL_VOLUME_EDITORS
        );

        $canAssignRegular = $this->canAutoAssign(
            $autoAssignation,
            Episciences_Review::SETTING_SYSTEM_CAN_ASSIGN_VOLUME_EDITORS
        );

        $shouldAssign = ($isSpecialIssue && $canAssignSpecial) || (!$isSpecialIssue && $canAssignRegular);

        return $shouldAssign ? $volume->getAssignableEditors() : [];
    }

    /**
     * @param array $suggestEditors
     * @return array<Episciences_Editor>
     * @throws Zend_Db_Statement_Exception
     */
    private function findSuggestEditors(array $suggestEditors): array
    {

        $editors = [];

        if (!empty($suggestEditors)) {
            foreach ($suggestEditors as $editorId) {
                $oEditor = new Episciences_Editor();
                $oEditor->findWithCAS($editorId);
                $oEditor->setTag(Episciences_Editor::TAG_SUGGESTED_EDITOR);
                $editors[$editorId] = $oEditor;
            }
        }

        return $editors;
    }


    /**
     * L'interface OAI implimentée par ArXiv ne supporte pas l'acces à une version individuelle :
     * Extraction de l'historique des versions d'un article
     * @param array $rawRecord
     * @return array
     */
    public static function extractVersionsFromArXivRaw(array $rawRecord): array
    {
        if (!isset($rawRecord['metadata']['arXivRaw']['version'])) {
            return [];
        }
        $historyVersions = $rawRecord['metadata']['arXivRaw']['version'];
        $versions = [];
        foreach ($historyVersions as $index => $version) {
            if (is_array($version)) { // exp. ['v1', 'v2', 'v3'..]
                $versions[] = substr($version['version'], 1);
            } else if ($index === 'version') {
                $versions[] = substr($version, 1);
                return $versions;
            }
        }
        return $versions;
    }

    /**
     * Sauvegarde les suggestions de l'auteur dans la BD
     * @param int $docId
     * @param array $data
     * @param string $suggestionType
     * @return bool
     */
    private function saveAuthorSuggestions(int $docId, array $data, string $suggestionType): bool
    {
        $values = [];
        foreach ($data as $value) {
            $option = $this->_db->quote($suggestionType);
            $value = $this->_db->quote($value);
            $values[] = '(' . $docId . ',' . $option . ',' . $value . ')';
        }
        $sql = 'INSERT INTO ' . T_PAPER_SETTINGS . ' (DOCID, SETTING, VALUE) VALUES ' . implode(',', $values);

        if (!$this->_db->query($sql)) {
            error_log('Failed to save ' . $suggestionType . ' for DOCID = ' . $docId);
            return false;
        }
        return true;
    }

    /**
     * Bloquer la soumission à Episciences d'une notice Hal vide de fichier pdf: solution provisoire
     * en attendant la création d'un portail qui contiendra uniquement les preprint avec documents.
     * @param string $record
     * @param string $id
     * @param string $format
     * @return bool
     */
    private static function isHalNotice(string $record, string $id, string $format = 'dcterms'): bool
    {
        $pattern = sprintf(
            '/<%1$s:identifier>https:\/\/[^\/]+\/%2$s(?:v\d+)?\/document<\/%1$s:identifier>/',
            preg_quote($format, '/'),
            preg_quote($id, '/')
        );

        $match = Episciences_Tools::extractPattern($pattern, $record);

        return empty($match);

    }

    /**
     *extraction de la date d'empargo.
     * @param string $record
     * @return string
     */
    private static function extractEmbargoDate(string $record): string
    {
        $datePattern = '\d{4}-\d{2}-\d{2}';
        $availPattern = sprintf('/<dcterms:available>(%s)<\/dcterms:available>/', $datePattern);

        $available = Episciences_Tools::extractPattern($availPattern, $record);

        // Handle possible HAL bug (empty or missing element)
        if (empty($available)) {
            $available = [date('Y-m-d')];
        }
        // Extract and return the first valid date pattern
        $dateMatch = Episciences_Tools::extractPattern('/' . $datePattern . '/', $available[0]);

        return $dateMatch[0] ?? date('Y-m-d');

    }

    /**
     * @param array $input
     * @param array $output
     * @param string $tag
     */
    public static function addIfNotExists(array $input, array &$output, string $tag = ''): void
    {
        $arrayDiff = array_diff_key($input, $output);
        foreach ($arrayDiff as $uid => $user) {
            if (!empty($tag) && method_exists($user, 'setTag')) {
                $user->setTag($tag);
            }
            $output[$uid] = $user;
        }
    }

    /**
     * @param Episciences_Paper $paper
     * @param array $managers
     * @param int $oldDocId
     * @param int $oldPaperStatus
     * @param array $tags
     * @param bool $canReplace
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    private static function notifyManagers(Episciences_Paper $paper, array $managers, int $oldDocId, int $oldPaperStatus = 0, array $tags = [], bool $canReplace = false): void
    {
        $translator = Zend_Registry::get('Zend_Translate');
        $defaultTemplateKey = Episciences_Mail_TemplatesManager::TYPE_PAPER_SUBMISSION_EDITOR_COPY; // default template

        $volume = Episciences_VolumesManager::find($paper->getVid());
        $section = Episciences_SectionsManager::find($paper->getSid());

        $message = '';
        $adminTags = $tags;

        // Préparation du lien vers l'article
        $view = Zend_Layout::getMvcInstance()->getView();

        $paperUrl = $view->url([
            'controller' => 'administratepaper',
            'action' => 'view',
            'id' => $paper->getDocid()
        ]);

        // Use the trusted APPLICATION_URL instead of $_SERVER['SERVER_NAME'] to prevent Host Header Injection in mail links.
        $paperUrl = rtrim(APPLICATION_URL, '/') . '/' . ltrim($paperUrl, '/');

        $adminTags[Episciences_Mail_Tags::TAG_PAPER_URL] = $paperUrl; // Lien de gestion de l'article


        if ($canReplace) {
            if ($oldPaperStatus === Episciences_Paper::STATUS_REFUSED) {// Si l'article a été déjà refusé
                $message = 'Cet article a été précédemment refusé dans sa première version, pour le consulter, merci de suivre ce lien : ';
                // Lien vers l'article qui a été déjà refusé
                $refusedPaperUrl = $view->url([
                    'controller' => 'administratepaper',
                    'action' => 'view',
                    'id' => $oldDocId

                ]);

                // Use the trusted APPLICATION_URL instead of $_SERVER['SERVER_NAME'] to prevent Host Header Injection in mail links.
                $refusedPaperUrl = rtrim(APPLICATION_URL, '/') . '/' . ltrim($refusedPaperUrl, '/');

                // Au lieu d'ajouter un template pour ce cas particulier, on ajoute ce  tags dans le template paper_submission_editor_copy
                $adminTags[Episciences_Mail_Tags::TAG_REFUSED_PAPER_URL] = $refusedPaperUrl;
            } else {
                $defaultTemplateKey = Episciences_Mail_TemplatesManager::TYPE_PAPER_SUBMISSION_UPDATED_EDITOR_COPY;
            }
        }

        /** @var Episciences_Editor | Episciences_User $recipient */
        foreach ($managers as $recipient) {
            // git #230
            $templateKey = ($canReplace || $paper->getEditor($recipient->getUid())) ? $defaultTemplateKey : Episciences_Mail_TemplatesManager::TYPE_PAPER_SUBMISSION_OTHERS_RECIPIENT_COPY; // re-initialisation
            $locale = $recipient->getLangueid();

            if (array_key_exists(Episciences_Mail_Tags::TAG_REFUSED_PAPER_URL, $adminTags)) {// Si l'article a déjà été refusé
                $message = $translator->translate($message, $locale);
                // Au lieu d'ajouter un template pour ce cas particulier, on ajoute ce tag dans le template paper_submission_editor_copy
                $adminTags[Episciences_Mail_Tags::TAG_REFUSED_ARTICLE_MESSAGE] = $message;
            }

            // default translations
            $noneFemale = $translator->translate('Aucune', $locale);
            $noneMale   = $translator->translate('Aucun', $locale);
            $outOfVol   = $translator->translate('Hors volume', $locale);
            $outOfSec   = $translator->translate('Hors rubrique', $locale);

            $adminTags = array_merge($adminTags, self::resolveVolumeAndSectionTags($volume, $section, $locale, $noneFemale, $noneMale, $outOfVol, $outOfSec));

            $adminTags [Episciences_Mail_Tags::TAG_SENDER_EMAIL] = Episciences_Auth::getEmail();
            $adminTags [Episciences_Mail_Tags::TAG_SENDER_FULL_NAME] = Episciences_Auth::getFullName();
            $adminTags [Episciences_Mail_Tags::TAG_ARTICLE_TITLE] = $paper->getTitle($locale, true);
            $adminTags [Episciences_Mail_Tags::TAG_AUTHORS_NAMES] = $paper->formatAuthorsMetadata($locale);

            if (!$canReplace) { // new submission only
                $rTag = $recipient instanceof Episciences_Editor ? $recipient->getTag() : null;
                if ($rTag === Episciences_Editor::TAG_VOLUME_EDITOR) {
                    $templateKey = Episciences_Mail_TemplatesManager::TYPE_PAPER_VOLUME_EDITOR_ASSIGN;
                } elseif ($rTag === Episciences_Editor::TAG_SECTION_EDITOR) {
                    $templateKey = Episciences_Mail_TemplatesManager::TYPE_PAPER_SECTION_EDITOR_ASSIGN;
                } elseif ($rTag === Episciences_Editor::TAG_SUGGESTED_EDITOR) {
                    $templateKey = Episciences_Mail_TemplatesManager::TYPE_PAPER_SUGGESTED_EDITOR_ASSIGN;
                }
            }

            Episciences_Mail_Send::sendMailFromReview($recipient, $templateKey, $adminTags, $paper);
        }
    }

    /**
     * Resolves volume and section mail tags from their respective objects.
     * Accepts false/null for $volume and $section (ZF1 find() returns false when not found).
     *
     * @param Episciences_Volume|bool|null    $volume
     * @param Episciences_Section|bool|null   $section
     * @return array<string, string|int>
     */
    private static function resolveVolumeAndSectionTags(
        mixed $volume,
        mixed $section,
        string $locale,
        string $noneFemale,
        string $noneMale,
        string $outOfVol,
        string $outOfSection
    ): array {
        $sName = !$section ? $outOfSection : $section->getName($locale);

        if (!$volume) {
            return [
                Episciences_Mail_Tags::TAG_VOLUME_NAME    => $outOfVol,
                Episciences_Mail_Tags::TAG_VOL_BIBLIOG_REF => $noneFemale,
                Episciences_Mail_Tags::TAG_VOLUME_YEAR    => $noneFemale,
                Episciences_Mail_Tags::TAG_VOLUME_NUMBER  => $noneMale,
                Episciences_Mail_Tags::TAG_VOLUME_TYPE    => $noneMale,
                Episciences_Mail_Tags::TAG_SECTION_NAME   => $sName,
            ];
        }

        return [
            Episciences_Mail_Tags::TAG_VOLUME_NAME    => $volume->getName($locale) ?: $noneMale,
            Episciences_Mail_Tags::TAG_VOL_BIBLIOG_REF => $volume->getBib_reference() ?: $noneFemale,
            Episciences_Mail_Tags::TAG_VOLUME_NUMBER  => $volume->getVol_num() ?: $noneMale,
            Episciences_Mail_Tags::TAG_VOLUME_YEAR    => $volume->getVol_year() ?: $noneFemale,
            Episciences_Mail_Tags::TAG_VOLUME_TYPE    => $volume->getVol_type() ?: $noneMale,
            Episciences_Mail_Tags::TAG_SECTION_NAME   => $sName,
        ];
    }

    /**
     * @param array $data
     * @param array $result
     * @throws Zend_Exception
     */
    private function saveAllAuthorSuggestions(array $data, array &$result): void
    {
        /**Zend_Translate_Adapter $translator */
        $translator = Zend_Registry::get('Zend_Translate');

        $suggestEditors = $this->getSuggestedEditorsFromPost($data);
        $jump = false;

        // Suggested reviewers
        if (array_key_exists('suggestReviewers', $data) &&
            count($data['suggestReviewers']) &&
            !$this->saveAuthorSuggestions($result['docId'], $data['suggestReviewers'], 'suggestedReviewer')

        ) {
            $result['message'] = $translator->translate("Échec de l'enregistrement de votre suggestion de relecteurs souhaités.");
            $jump = true;

        }

        // Unwanted reviewers
        if (!$jump &&
            array_key_exists('unwantedReviewers', $data) &&
            count($data['unwantedReviewers']) &&
            !$this->saveAuthorSuggestions($result['docId'], $data['unwantedReviewers'], 'unwantedReviewer')

        ) {
            $result['message'] = $translator->translate("Échec de l'enregistrement de votre suggestion de relecteurs non souhaités.");
            $jump = true;
        }

        // Suggested editors
        if (!$jump &&
            count($suggestEditors) && !$this->saveAuthorSuggestions($result['docId'], $suggestEditors, 'suggestedEditor')) {
            $result['message'] = $translator->translate("Échec de l'enregistrement de votre suggestion de rédacteurs.");
        }
    }

    /**
     * @param array $data
     * @param $paperId
     * @param $vid
     * @param $sid
     * @return array
     */

    private function buildValuesToPopulatePaper(array $data, $paperId = null, $vid = null, $sid = null): array
    {
        $values = [];
        $identifier = $data['search_doc']['docId'];

        self::processBasicIdentifier($identifier, $data);

        $values['IDENTIFIER'] = $identifier;
        $values['REPOID'] = $data['search_doc']['repoId'];
        $values['RVID'] = RVID;
        $values['VERSION'] = is_numeric($data['search_doc']['version']) ? $data['search_doc']['version'] : 1;
        $values['VID'] = Ccsd_Tools::ifsetor($data[self::POSTED_VOLUME_KEY], 0);
        $values['SID'] = Ccsd_Tools::ifsetor($data[self::POSTED_SECTION_KEY], 0);
        $values['UID'] = Episciences_Auth::getUid();

        // Default submission status and date
        $values['STATUS'] = Episciences_Paper::STATUS_SUBMITTED;
        $values['SUBMISSION_DATE'] = date("Y-m-d H:i:s");

        // Metadata
        $values['RECORD'] = $data['xml'];
        $values['AUTHOR_COMMENT'] = $data[self::COVER_LETTER_COMMENT_ELEMENT_NAME] ?? '';
        $values['FILE_AUTHOR'] = $data[self::COVER_LETTER_FILE_ELEMENT_NAME] ?? '';

        // Handle specific context overrides
        if ($paperId) {
            $values['PAPERID'] = $paperId;
            $values['STATUS'] = Episciences_Paper::STATUS_BEING_REVIEWED;
        }

        if ($vid) {
            $values['VID'] = $vid;
        }

        if ($sid) {
            $values['SID'] = $sid;
        }

        // Replacement handling
        $canReplace = (bool)Ccsd_Tools::ifsetor($data['can_replace'], false);

        if ($canReplace) {
            $oldStatus = $data['old_paper_status'] ?? null;
            // Only a paper that has not been reviewed yet is updated in place. A refused paper that the journal
            // accepts to receive again keeps its row: the new version is a new row with the same paper id
            $isUpdatable = in_array($oldStatus, Episciences_Paper::STATUS_REPLACEABLE_IN_PLACE, true);

            if (isset($data['old_docid']) && $isUpdatable) {
                $values['DOCID'] = (int)$data['old_docid'];
                $values['STATUS'] = (int)Ccsd_Tools::ifsetor($oldStatus, $values['STATUS']);

                // The paper replaced in place keeps its submission date (set from the stored paper).
                // A refused paper submitted again is a new submission: it gets the current date
                if (!empty($data['old_submissiondate'])) {
                    $values['SUBMISSION_DATE'] = $data['old_submissiondate'];
                }
            }

            $values['PAPERID'] = (int)Ccsd_Tools::ifsetor($data['old_paperid'], 0);
            $values['VID'] = (int)Ccsd_Tools::ifsetor($data['old_paper_vid'], $values['VID']);
            $values['SID'] = (int)Ccsd_Tools::ifsetor($data['old_paper_sid'], $values['SID']);
        }

        // Optional concept reference
        if (isset($data['concept_identifier'])) {
            $values['concept_identifier'] = $data['concept_identifier'];
        }

        return $values;
    }


    public const REPLACEMENT_ERROR_NOT_FOUND = "Le document que vous souhaitez remplacer est introuvable. Merci de relancer la recherche de votre document.";
    public const REPLACEMENT_ERROR_NOT_OWNER = "Seul l'auteur d'un document peut en déposer une nouvelle version. Si vous êtes l'auteur, merci de vous connecter avec le compte utilisé lors de la première soumission.";
    public const REPLACEMENT_ERROR_NOT_REPLACEABLE = "Le processus de publication de cet article est en cours, vous ne pourrez donc pas le remplacer.";

    /**
     * Tell why a stored paper cannot be replaced by a new version.
     *
     * @param Episciences_Paper|null $storedPaper the paper to replace, as stored in the database
     * @param bool $isOwner whether the user who submits the new version owns the stored paper
     * @param bool $canResubmitRefused whether the journal accepts a new submission of a refused paper
     * @return string|null a translatable message, or null if the paper can be replaced
     */
    public static function getReplacementError(?Episciences_Paper $storedPaper, bool $isOwner, bool $canResubmitRefused): ?string
    {
        if ($storedPaper === null) {
            return self::REPLACEMENT_ERROR_NOT_FOUND;
        }

        if (!$isOwner) {
            return self::REPLACEMENT_ERROR_NOT_OWNER;
        }

        $isResubmittable = $canResubmitRefused && $storedPaper->getStatus() === Episciences_Paper::STATUS_REFUSED;

        return ($storedPaper->canBeReplacedInPlace() || $isResubmittable) ? null : self::REPLACEMENT_ERROR_NOT_REPLACEABLE;
    }

    /**
     * Set the values of the searched document, as resolved on the server (record, concept identifier, version,
     * update datetime), in place of those posted by the form.
     *
     * @param array<string, mixed> $formValues
     * @param array{record: string, conceptIdentifier: ?string, hookVersion: ?float, update: ?string} $document
     * @return array<string, mixed>
     */
    public static function applySubmittedDocument(array $formValues, array $document): array
    {
        $formValues['xml'] = $document[SubmittedRecord::RECORD];

        foreach ([
            'concept_identifier' => $document[SubmittedRecord::CONCEPT_IDENTIFIER],
            Episciences_Repositories_CryptologyePrint_Hooks::UPDATE_DATETIME => $document[SubmittedRecord::UPDATE_DATETIME],
        ] as $key => $value) {
            unset($formValues[$key]);

            if ($value !== null) {
                $formValues[$key] = $value;
            }
        }

        $version = $document[SubmittedRecord::VERSION];

        if ($version !== null) {
            $formValues['h_version'] = $version;
            $formValues['search_doc'] = ['version' => $version, 'h_version' => $version] + (array)($formValues['search_doc'] ?? []);
        }

        return $formValues;
    }

    /**
     * @param array $post
     * @return array
     */
    private function getSuggestedEditorsFromPost(array $post): array
    {

        if (isset($post['suggestEditors']) && (!isset($post['can_replace']) || !$post['can_replace'])) {
            return array_filter((array)$post['suggestEditors'], static function ($value) {
                return !empty($value);
            });
        }

        return [];

    }

    /**
     * Update the paper linked data from the HAL TEI of the paper version: related works and SWHID
     * @param Episciences_Paper $paper
     * @param bool $refreshTei read the TEI from HAL again instead of the cached one, so that the linked data
     *                         edited on HAL without a new version are seen (update of the paper record);
     *                         when HAL does not return it, the TEI cached before, if any, is read
     * @param HalTeiSource|null $source document version to read, when it differs from the paper version
     *                                  (update of the record to the version of the archive); null: the paper version
     * @return int
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public static function datasetsProcessing(Episciences_Paper $paper, bool $refreshTei = false, ?HalTeiSource $source = null): int
    {
        if (!Episciences_Repositories::isFromHalRepository($paper->getRepoid())) {
            return 0;
        }

        // The TEI holds the related works with their relation and resource types (<relatedItem>)
        // and the SWHID (<idno type="swhid">), which the search fields do not all give.
        // A failed request is reported by the TEI cache manager.
        // 0 = latest version, as for the publication date (PublicationDateResolver)
        $source ??= HalTeiSource::ofPaper($paper);

        if ($refreshTei) {
            Episciences_Hal_TeiCacheManager::refresh($source);
        }

        $tei = Episciences_Hal_TeiCacheManager::fetchAndGet($source);

        // A TEI without the document (unreadable, unavailable) yields no linked data
        return self::processDatasets($paper, TeiLinkedDataParser::parse($tei) ?? []);
    }

    /**
     * @param array $options
     * @return string
     * @throws Zend_Exception
     */
    private static function buildNewVersionDescription(array $options = []): string
    {
        $latestVersion = $options['version'] ?? 1;
        $repoId = $options['repoId'] ?? 0;
        $translator = Zend_Registry::get('Zend_Translate');
        $vCodeMsg = '<code>' . $latestVersion . '</code>';
        $description = $translator->translate('Veuillez vérifier :');
        $description .= '<ol><li>';
        $description .= $translator->translate('La version du document');
        $description .= ' ( ';
        $description .= $translator->translate('nombre uniquement');
        $description .= ', ' . mb_strtoupper($translator->translate('supérieur à ')) . ' ';
        $description .= $vCodeMsg;
        $description .= $translator->translate(' :');
        $description .= ' <mark>';
        $description .= $translator->translate('dernière version soumise à la revue');
        $description .= '</mark>';
        $description .= ' )</li><li>';
        $description .= $translator->translate("La nouvelle version a bien été mise en ligne dans l'archive ouverte/l'entrepôt");
        $description .= ' (<mark> ' . mb_strtoupper(Episciences_Repositories::getLabel($repoId)) . ' </mark>)';
        $description .= '</li></ol>';

        return $description;

    }

    /**
     * @param Episciences_Paper $paper
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    private static function fetchNewVersionFormDefaultValues(Episciences_Paper $paper): array
    {

        $isTmp = $paper->isTmp();

        $repository = $paper->getRepoid();
        $identifier = $paper->getIdentifier();
        $version = (int)$paper->getVersion();
        $repoId = $paper->getRepoid();

        if ($isTmp) {
            $firstSubmission = Episciences_PapersManager::get($paper->getPaperid());

            if ($firstSubmission) {
                $repository = $firstSubmission->getRepoid();
                $identifier = $firstSubmission->getIdentifier();
                $repoId = $firstSubmission->getRepoid();
            }

        }

        $result = Episciences_Repositories::callHook('hookIsIdentifierCommonToAllVersions', ['repoId' => $repoId]);
        $isIdentifierCommonToAllVersions = empty($result) ? true : ($result['result'] ?? true);

        $identifier = rtrim(Episciences_Repositories_Common::removeDateTimePattern($identifier), '/');

        $defaults['isIdentifierCommonToAllVersions'] = $isIdentifierCommonToAllVersions;
        $defaults['repoId'] = $repository;
        $defaults['docId'] = $isIdentifierCommonToAllVersions ? $identifier : ''; //NB. Pour Zenodo, un identifiant différent par version, d’où l’initialisation de sa valeur par défaut à ''
        $defaults['version'] = $version;

        return $defaults;

    }

    /**
     * fetch labels from repositories
     * @param array $settings
     * @return array
     */
    public static function getRepositoriesLabels(array $settings = []): array
    {

        // fetch repositories
        if (array_key_exists('repositories', $settings) && !empty($settings['repositories'])) {
            $repositories = $settings['repositories'];
        } else {
            $repositories = array_keys(Episciences_Repositories::getRepositories());
            unset($repositories[0]);
        }

        $options = [];

        foreach ($repositories as $repoId) {
            $label = Episciences_Repositories::getLabel($repoId);

            if ('' !== $label) {
                $options[$repoId] = Episciences_Repositories::getLabel($repoId);
            }
        }

        return $options;

    }

    /**
     * @param Zend_Form $form
     * @param bool $required
     * @return Zend_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */

    public static function addPaperArxivPwdElement(Zend_Form $form, bool $required): Zend_Form
    {

        $translator = Zend_Registry::get('Zend_Translate');

        $description = !$required ?
            $translator->translate("Si vous le souhaitez et si la revue vous le demande, vous pouvez partager") :
            $translator->translate('La revue vous demande de partager');
        $description .= ' ';
        $description .= $translator->translate("ici le mot de passe papier lui permettant de mettre à jour ce papier dans arXiv, en particulier pour mettre en ligne la version finale mise en page de votre article. Ce mot de passe est chiffré et sera automatiquement supprimé à la publication de l'article. Seuls les gestionnaires de votre article ont accès à ce mot de passe.");
        $description .= ' (';
        $description .= sprintf(ucfirst($translator->translate("le nombre maximum de caractères autorisé est de <strong>%u</strong>")), MAX_PWD_INPUT_SIZE);
        $description .= ')';


        $form->addElement('password', 'paperPassword', ([
            'required' => $required,
            'autocomplete' => 'off',
            'label' => $translator->translate('Mot de passe papier arXiv'),
            'maxlength' => MAX_PWD_INPUT_SIZE,
            'description' => $description,
            'style' => 'width:55%;'

        ]));

        $form->addElement('hidden', 'h_requiredPwd', ([
            'value' => (int)$required
        ]));

        return $form;

    }

    /**
     * Stores the enrichment of a paper: a failure is reported as a warning (with the enrichment key)
     * and the other enrichments are still stored
     *
     * @param Episciences_Paper $paper
     * @param array $enrichment
     * @return int
     */

    public static function enrichmentProcess(Episciences_Paper $paper, array $enrichment = []): int
    {
        $failures = [];
        $insertedRows = self::storeEnrichment($paper, $enrichment, $failures);

        foreach ($failures as $key => $failure) {
            trigger_error(
                sprintf('Enrichment %s failed for docid %s: %s', $key, $paper->getDocid(), $failure),
                E_USER_WARNING
            );
        }

        return $insertedRows;
    }

    /**
     * Same as enrichmentProcess(), but the failures are thrown, in a single exception, once the other enrichments
     * are stored: the processing that follows the save of a paper, and the update of its record, report it
     * and count the rows stored
     *
     * @param Episciences_Paper $paper
     * @param array<string, mixed> $enrichment
     * @return int
     * @throws PartiallyStoredException
     */
    public static function storeEnrichmentOrFail(Episciences_Paper $paper, array $enrichment): int
    {
        $failures = [];
        $insertedRows = self::storeEnrichment($paper, $enrichment, $failures);

        if ($failures !== []) {
            $reported = [];
            foreach ($failures as $key => $failure) {
                $reported[] = $key . ' (' . $failure . ')';
            }
            throw new PartiallyStoredException('Enrichment not stored: ' . implode('; ', $reported), $insertedRows);
        }

        return $insertedRows;
    }

    /**
     * Stores each enrichment of a paper; a failure of one of them does not prevent the others
     *
     * @param Episciences_Paper $paper
     * @param array<string, mixed> $enrichment
     * @param array<string, string> $failures filled with the enrichment key => exception class and message
     * @return int
     */
    private static function storeEnrichment(Episciences_Paper $paper, array $enrichment, array &$failures): int
    {
        $insertedRows = 0;

        foreach ($enrichment as $key => $values) {

            if (!in_array($key, Episciences_Repositories_Common::AVAILABLE_ENRICHMENT, true)) {
                continue;
            }

            try {
                $insertedRows += self::storeEnrichmentValue($paper, (string)$key, $values);
            } catch (Throwable $e) {
                // Throwable: an unexpected payload fails with a TypeError, the exception class tells it apart
                $failures[(string)$key] = $e::class . ': ' . $e->getMessage();

                if ($e instanceof PartiallyStoredException) {
                    // The other related identifiers were stored
                    $insertedRows += $e->getAffectedRows();
                }
            }
        }

        return $insertedRows;
    }

    /**
     * @param Episciences_Paper $paper
     * @param string $key one of Episciences_Repositories_Common::AVAILABLE_ENRICHMENT
     * @param mixed $values
     * @return int
     * @throws JsonException|Zend_Db_Exception
     */
    private static function storeEnrichmentValue(Episciences_Paper $paper, string $key, mixed $values): int
    {
        $paperId = $paper->getPaperId();
        $jsonVals = json_encode($values, JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        if ($key === Episciences_Repositories_Common::CONTRIB_ENRICHMENT) {
            // The contributors of the repository win; the ORCID and affiliations already stored are kept
            return is_array($values) ? Episciences_Paper_Authors_Repository::syncFromPaperOrFail($paper, $values) : 0;
        }

        if ($key === Episciences_Repositories_Common::CITATIONS) {

            if (empty($values)) {
                return 0;
            }

            $oCitations = new Episciences_Paper_Citations();
            $oCitations
                ->setCitation($jsonVals)
                ->setDocId($paper->getDocid())
                ->setSourceId($paper->getRepoid());

            return Episciences_Paper_Citations_Repository::insertOrFail([$oCitations]);
        }

        if ($key === Episciences_Repositories_Common::PROJECTS) {
            return Episciences_Paper_ProjectsManager::insert([
                'funding' => $jsonVals,
                'paperId' => $paper->getPaperid(),
                'source_id' => $paper->getRepoid()
            ]);
        }

        if ($key === Episciences_Repositories_Common::RESOURCE_TYPE_ENRICHMENT) {
            $paper->setType(self::processAndPrepareType($values));
            $paper->forceType();
            return $paper->save() ? 1 : 0;
        }

        // The submitted enrichment is client controlled: processDatasets() takes an array
        if ($key === Episciences_Repositories_Common::RELATED_IDENTIFIERS && is_array($values)) {
            return self::processDatasets($paper->getDocid(), $values);
        }

        if ($key === Episciences_Repositories_Common::LICENSE_ENRICHMENT) {
            // Only for the repositories whose license is not fetched from their API; validated (HTTP(S) URL or SPDX identifier)
            return (new EnrichmentLicense())->store($paper, $values);
        }

        return 0;
    }

    /**
     * @param string|array|null $type
     * @return array
     */

    public static function processAndPrepareType(string|array|null $type = null): array
    {

        if (empty($type)) {
            return [];
        }

        $types = (array)$type;
        $currentType = strtolower(reset($types));

        $currentType = str_replace('info:eu-repo/semantics/', '', $currentType);

        if ($currentType === Episciences_Paper::OTHER_TYPE) {
            $currentType = strtolower(end($types));
        }

        $search = [' ', Episciences_Paper::JOURNAL_ARTICLE_TYPE_TITLE, Episciences_Paper::REGULAR_ARTICLE_TYPE_TITLE, Episciences_Paper::WORKING_PAPER_TYPE_TITLE, Episciences_Paper::PUBLICATION_TYPE_TITLE, Episciences_Paper::JOURNAL_TYPE_TITLE, Episciences_Paper::CONFERENCE_PAPER_TYPE_TITLE];
        $replace = ['', Episciences_Paper::ARTICLE_TYPE_TITLE, Episciences_Paper::ARTICLE_TYPE_TITLE, Episciences_Paper::ARTICLE_TYPE_TITLE, Episciences_Paper::ARTICLE_TYPE_TITLE, Episciences_Paper::ARTICLE_TYPE_TITLE, Episciences_Paper::CONFERENCE_TYPE];

        $currentType = str_replace($search, $replace, $currentType);

        if (in_array($currentType, Episciences_Paper::PREPRINT_TYPES, true)) {
            $currentType = Episciences_Paper::DEFAULT_TYPE_TITLE;
        }

        return [Episciences_Paper::TITLE_TYPE => $currentType];

    }

    /**
     * The type of a repository record (e.g. resource type, kinds of data) makes the paper a software,
     * by the rule that sets the type of the paper (processAndPrepareType())
     *
     * @param string|array<mixed>|null $type values of the type; nested lists (multiple fields) are flattened
     */
    public static function isSoftwareType(string|array|null $type): bool
    {
        $values = [];
        $types = (array)$type;

        array_walk_recursive($types, static function (mixed $value) use (&$values): void {
            if (is_string($value)) {
                $values[] = $value;
            }
        });

        return (self::processAndPrepareType($values)[Episciences_Paper::TITLE_TYPE] ?? '') === Episciences_Paper::SOFTWARE_TYPE_TITLE;
    }


    /**
     * Whether $repoId's related identifiers arrive DataCite-shaped
     * (identifier/relation/resource_type/scheme) rather than as a plain list
     * of identifier strings.
     */
    private static function isDataCiteShapedRepo(int $repoId): bool
    {
        return $repoId === (int)Episciences_Repositories::ZENODO_REPO_ID
            || $repoId === (int)Episciences_Repositories::ARCHE_ID
            || $repoId === (int)Episciences_Repositories::BAOBAB_REPO_ID
            || Episciences_Repositories::isDspace($repoId);
    }

    /**
     * Stores a HAL link the way a manual addition does
     * (AdministratelinkeddataController::addldAction()), with HAL's full
     * citation as metadata when HAL returns one:
     * - a software deposit (HAL docType_s SOFTWARE) is stored as software under
     *   its HAL id without version, with its SWHID and codemeta;
     * - anything else is stored as a publication under its HAL id as found.
     * The related identifier's resource_type only decides when HAL does not
     * answer: HAL's own document type wins otherwise.
     *
     * @param array<string, mixed> $options
     * @param list<string> $failures receives the metadata that could not be stored (the link is stored without it)
     * @throws Zend_Db_Exception
     */
    private static function addHalDataset(int $docId, string $value, string $resourceType, array $options, array &$failures): int
    {
        $parsedHalId = Episciences_Tools::splitHalIdentifier($value);

        if ($parsedHalId === null) {
            return 0;
        }

        [$halId, $halIdWithoutVersion, $version] = $parsedHalId;

        // The same HAL document may already be linked with or without a version suffix
        if (Episciences_Paper_DatasetsManager::hasHalDocument($docId, $halIdWithoutVersion)) {
            return 0;
        }

        $citation = json_decode(Episciences_SoftwareHeritageTools::getCitationsFullFromHal($halIdWithoutVersion, $version));
        $halDoc = $citation->response->docs[0] ?? null;

        $isSoftware = $halDoc !== null
            ? ($halDoc->docType_s ?? '') === 'SOFTWARE'
            : strcasecmp($resourceType, Episciences_Paper_Dataset::SOFTWARE_CODE) === 0;

        $metatext = [];

        if (!empty($halDoc->citationFull_s)) {
            $metatext['citationFull'] = $halDoc->citationFull_s;
        }

        if ($isSoftware) {
            if (!empty($halDoc->swhidId_s[0])) {
                $metatext['swhidId'] = $halDoc->swhidId_s[0];
            }

            $codeMeta = json_decode(Episciences_SoftwareHeritageTools::getCodeMetaFromHal($halId), true);

            if (!empty($codeMeta)) {
                $metatext['codemeta'] = $codeMeta;
            }
        }

        $metadataId = null;

        if ($metatext !== []) {
            $datasetMetadata = new Episciences_Paper_DatasetMetadata();
            $datasetMetadata->setMetatext(json_encode($metatext, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $metadataId = self::insertDatasetMetadata($datasetMetadata, $value, $failures);
        }

        return Episciences_Paper_DatasetsManager::addDatasetFromSubmissionOrFail(
            $docId,
            Episciences_Paper_Dataset::HAL_CODE,
            $isSoftware ? $halIdWithoutVersion : $halId,
            $isSoftware ? Episciences_Paper_Dataset::SOFTWARE_CODE : Episciences_Paper_Dataset::PUBLICATION,
            $metadataId,
            $options
        );
    }

    /**
     * Stores the linked data (related identifiers) of a paper.
     * Each identifier is stored on its own: a failure (unexpected value, database) does not prevent the others.
     * A dataset whose metadata cannot be stored is kept without metadata.
     *
     * @param Episciences_Paper|int $paper
     * @param array<mixed>|null $allDatasets
     * @return int number of inserted rows
     * @throws LinkedDataNotStoredException after the other identifiers are stored, when an identifier or its metadata
     *                                      could not be: the processing that follows the save of a paper reports it
     */
    public static function processDatasets(Episciences_Paper|int $paper, ?array $allDatasets = []): int
    {
        $affectedRows = 0;
        if (!$allDatasets) {
            return $affectedRows;
        }

        $current = $paper;

        if (!($paper instanceof Episciences_Paper)) {

            try {
                $current = Episciences_PapersManager::get($paper, false);
            } catch (Zend_Db_Statement_Exception $e) {
                trigger_error($e->getMessage());
                return 0;
            }

        }

        $noProcessed = [];
        $failures = [];
        $docId = $current->getDocid();
        $repoId = $current->getRepoid();
        $isDataCiteShaped = self::isDataCiteShapedRepo($repoId);

        $options = ['sourceId' => $repoId];

        foreach ($allDatasets as $datasets) {
            /*
                        ["identifier"] => string(48) "https://hdl.handle.net/21.11115/0000-0016-7FC9-8"
                        ["relation"] => string(7) "HasPart"
                        ["resource_type"] => string(7) "dataset"
                        ["scheme"] => string(3) "url"
            */
            if (!is_array($datasets)) {
                // The submitted enrichment is client controlled: an entry that is not a list is ignored
                continue;
            }

            // One related identifier with its relation (DataCite shaped repositories, HAL TEI), or a list of identifiers
            $isRelatedIdentifier = $isDataCiteShaped || array_key_exists('identifier', $datasets);
            $entryOptions = $options;

            foreach ($datasets as $key => $value) {

                if ($isRelatedIdentifier) {

                    if ($key !== 'identifier') {
                        continue;
                    }

                    // DataCite relation types are stored in the linked data vocabulary ("references" when unknown)
                    $entryOptions['relationship'] = RelationshipMapper::fromDataCite(
                        is_string($datasets['relation'] ?? null) ? $datasets['relation'] : ''
                    );
                }

                try {
                    $affectedRows += self::storeLinkedIdentifier(
                        $docId,
                        $value,
                        is_string($datasets['resource_type'] ?? null) ? $datasets['resource_type'] : '',
                        $entryOptions,
                        $noProcessed,
                        $failures
                    );
                } catch (Throwable $e) {
                    // Throwable: an unexpected value fails with a TypeError, the exception class tells it apart
                    $failures[] = self::describeLinkedDataFailure($value, $e);
                }
            }
        }

        // Once, after the loop: values whose DOI lookup failed are stored as is
        if (!empty($noProcessed)) {
            try {
                $affectedRows += self::forceAddingDatasets($current, $noProcessed);
            } catch (Throwable $e) {
                $failures[] = self::describeLinkedDataFailure(
                    implode(', ', array_column(array_merge(...array_values($noProcessed)), 'value')),
                    $e
                );
            }
        }

        if ($failures !== []) {
            throw new LinkedDataNotStoredException('Linked data not stored: ' . implode('; ', $failures), $affectedRows);
        }

        return $affectedRows;

    }

    /**
     * Stores the linked data of a repository record (linked data hooks), then reindexes the paper when it is published
     * and some rows were stored, also when other linked data could not be: the failure is thrown after the reindex.
     *
     * @param array<mixed>|null $linkedIdentifiers
     * @return int number of inserted rows
     * @throws LinkedDataNotStoredException|Zend_Db_Statement_Exception
     */
    public static function processLinkedDataAndReindex(int $docId, ?array $linkedIdentifiers): int
    {
        try {
            $affectedRows = self::processDatasets($docId, $linkedIdentifiers);
        } catch (LinkedDataNotStoredException $e) {
            self::reindexPublishedPaper($docId, $e->getAffectedRows());
            throw $e;
        }

        self::reindexPublishedPaper($docId, $affectedRows);
        return $affectedRows;
    }

    /**
     * @throws Zend_Db_Statement_Exception
     */
    private static function reindexPublishedPaper(int $docId, int $affectedRows): void
    {
        if ($affectedRows <= 0) {
            return;
        }

        $paper = Episciences_PapersManager::get($docId, false);

        if ($paper && $paper->isPublished()) {
            try {
                SolrIndexing::enqueueIndex($paper->getDocid());
            } catch (Exception $e) {
                trigger_error($e->getMessage());
            }
        }
    }

    /**
     * Stores one related identifier of a paper
     *
     * @param array<string, mixed> $options
     * @param array<string, list<array{value: string, relation: string}>> $noProcessed receives the DOIs whose lookup failed
     * @param list<string> $failures receives the metadata that could not be stored (the dataset is stored without it)
     * @return int number of inserted rows
     * @throws Zend_Db_Exception
     */
    private static function storeLinkedIdentifier(
        int $docId,
        mixed $value,
        string $resourceType,
        array $options,
        array &$noProcessed,
        array &$failures
    ): int
    {
        if (!is_scalar($value)) {
            throw new UnexpectedValueException('Unexpected related identifier: ' . get_debug_type($value));
        }

        $value = trim((string)$value);

        // Skip existing Dataset
        if ($value === '' || Episciences_Paper_DatasetsManager::findByValue($docId, $value) !== null) {
            return 0;
        }

        $typeLd = Episciences_Tools::checkValueType($value);
        $doi = Episciences_DoiTools::cleanDoi($value);

        if (Episciences_Tools::isDoi($doi)) {
            // A doi.org URL is stored as a bare DOI, like any other DOI
            if (Episciences_Paper_DatasetsManager::findByValue($docId, $doi) !== null) {
                return 0;
            }

            $result = Episciences_DoiTools::getMetadataFromDoi($doi);

            if (empty($result)) {
                // Each value carries its own relation type: append, don't
                // overwrite, so failures don't lose siblings sharing the type.
                $noProcessed[Episciences_Paper_Dataset::DOI_CODE][] = [
                    'value' => $doi,
                    'relation' => $options['relationship'] ?? Episciences_Paper_DatasetsManager::RELATION_TYPE_SOFTWARE,
                ];
                return 0;
            }

            $epiDM = new Episciences_Paper_DatasetMetadata();
            $epiDM->setMetatext($result);

            return Episciences_Paper_DatasetsManager::addDatasetFromSubmissionOrFail(
                $docId,
                Episciences_Paper_Dataset::DOI_CODE,
                $doi,
                self::datasetCodeFromCsl($docId, $result),
                self::insertDatasetMetadata($epiDM, $doi, $failures),
                $options
            );
        }

        if ($typeLd === Episciences_Paper_Dataset::SOFTWARE_CODE) {
            return Episciences_Paper_DatasetsManager::addDatasetFromSubmissionOrFail($docId, $typeLd, $value, $typeLd, null, $options);
        }

        if ($typeLd === Episciences_Paper_Dataset::HANDLE_CODE) {
            $value = Episciences_Tools::cleanHandle($value);
            return Episciences_Paper_DatasetsManager::addDatasetFromSubmissionOrFail($docId, $typeLd, $value, $typeLd, null, $options);
        }

        if ($typeLd === Episciences_Paper_Dataset::HAL_CODE) {
            return self::addHalDataset($docId, $value, $resourceType, $options, $failures);
        }

        return 0;
    }

    /**
     * Dataset code of a DOI, from its CSL metadata
     */
    private static function datasetCodeFromCsl(int $docId, string $csl): string
    {
        try {
            $aResult = json_decode($csl, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            trigger_error($e->getMessage());
            return Episciences_Paper_Dataset::UNDEFINED_CODE;
        }

        $typeFromCsl = is_array($aResult) ? ($aResult['type'] ?? Episciences_Paper_Dataset::UNDEFINED_CODE) : Episciences_Paper_Dataset::UNDEFINED_CODE;

        if (!is_string($typeFromCsl) || !array_key_exists($typeFromCsl, Episciences_Paper_Dataset::$_datasetsLabel)) {
            $reportedType = is_string($typeFromCsl) ? $typeFromCsl : get_debug_type($typeFromCsl);
            trigger_error(sprintf('[Paper [#%s]: Add missing code "%s" to %s', $docId, $reportedType, 'Episciences_Paper_Dataset::$_datasetsLabel'));
            return Episciences_Paper_Dataset::UNDEFINED_CODE;
        }

        return Episciences_Paper_Dataset::$_datasetsLabel[$typeFromCsl];
    }

    /**
     * Stores the metadata of a dataset: when it cannot be, the dataset is still stored, without metadata,
     * and the failure is reported with the other ones of processDatasets()
     *
     * @param list<string> $failures
     * @return int|null id of the metadata, null without metadata
     */
    private static function insertDatasetMetadata(Episciences_Paper_DatasetMetadata $metadata, string $value, array &$failures): ?int
    {
        try {
            return Episciences_Paper_DatasetsMetadataManager::insertOrFail([$metadata]);
        } catch (Throwable $e) {
            $failures[] = self::describeLinkedDataFailure('metadata of ' . $value, $e);
            return null;
        }
    }

    private static function describeLinkedDataFailure(mixed $value, Throwable $e): string
    {
        $label = is_scalar($value) ? (string)$value : get_debug_type($value);
        return sprintf('%s (%s: %s)', $label, $e::class, $e->getMessage());
    }

    /**
     * @param Episciences_Paper $paper
     * @param array $data
     * @return void
     * @throws Zend_File_Transfer_Exception
     */

    public function processCoverLetterAndDataDescriptor(Episciences_Paper $paper, array $data): void
    {

        $filesPath = [];

        if (isset($data[self::COVER_LETTER_FILE_ELEMENT_NAME])) {
            $filesPath[self::COVER_LETTER_FILE_ELEMENT_NAME] = sprintf('%s/comments/', REVIEW_FILES_PATH . $paper->getDocid());
        }

        if (isset($data[self::DD_FILE_ELEMENT_NAME])) {
            $filesPath[self::DD_FILE_ELEMENT_NAME] = sprintf('%s/dd/', REVIEW_FILES_PATH . $paper->getDocid());
        }


        $uploader = new Uploader($filesPath);

        $uploadsInfo = $uploader->upload()->getInfo();

        self::saveDataDescriptor($uploadsInfo, $paper);

        $coveLetterFile = $data[self::COVER_LETTER_FILE_ELEMENT_NAME] ?? '';

        if (isset($uploadsInfo[Uploader::UPLOADED_FILES_KEY][self::COVER_LETTER_FILE_ELEMENT_NAME])) {
            /** @var File $coveLetterFile */
            $coveLetterFile = $uploadsInfo[Uploader::UPLOADED_FILES_KEY][self::COVER_LETTER_FILE_ELEMENT_NAME];
            $coveLetterFile = $coveLetterFile->getName();
        }

        $coverLetter = [
            "message" => $data[self::COVER_LETTER_COMMENT_ELEMENT_NAME] ?? '',
            "attachedFile" => $coveLetterFile
        ];

        Episciences_CommentsManager::saveCoverLetter($paper, $coverLetter, true);

    }

    /**
     * @param Ccsd_Form $form
     * @param array $group
     * @param string $type
     * @param bool $withRequiredHiddenElement
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    private static function addDdElement(Ccsd_Form $form, array &$group, string $type = Episciences_Paper::DATASET_TYPE_TITLE, bool $withRequiredHiddenElement = true): Ccsd_Form
    {

        $availableExtensions = ['pdf'];

        if ($type === (Episciences_Paper::SOFTWARE_TYPE_TITLE)) {
            $label = 'Descripteur de logiciel';
        } elseif ($type === Episciences_Paper::DATASET_TYPE_TITLE) {
            $label = 'Descripteur de données';
        } else {
            $label = '';
        }

        $form->addElement('file', self::DD_FILE_ELEMENT_NAME, [
            'required' => true,
            'id' => self::DD_FILE_ELEMENT_NAME,
            'label' => $label,
            'description' => Episciences_Tools::buildAttachedFilesDescription($availableExtensions),
            'valueDisabled' => true,
            'maxFileSize' => MAX_FILE_SIZE,
            'validators' => [
                'Count' => [false, 1],
                'Extension' => [false, implode(',', $availableExtensions)],
                'Size' => [false, MAX_FILE_SIZE],
                new Episciences_Form_Validate_MimeType()
            ]
        ]);


        if ($withRequiredHiddenElement) {
            $hiddenElementName = sprintf('%s_is_required', self::DD_FILE_ELEMENT_NAME);
            $form->addElement(new Zend_Form_Element_Hidden($hiddenElementName));
        }

        if ($group) {
            $group[] = self::DD_FILE_ELEMENT_NAME;
            if (isset($hiddenElementName)) {
                $group[] = $hiddenElementName;
            }
        }

        return $form;
    }


    /**
     * DD new version form
     * @return Ccsd_Form
     */
    public static function getDDNewVersionForm(): \Ccsd_Form
    {
        $form = new Ccsd_Form();

        $form->setAttrib('enctype', 'multipart/form-data');
        $form->setAttrib('class', 'form-horizontal');
        $form->addElementPrefixPath('Episciences_Form_Decorator', 'Episciences/Form/Decorator/', 'decorator');

        $group = [];

        try {

            $form->addElement('hash', 'no_csrf_foo', array('salt' => 'unique'));
            $form->getElement('no_csrf_foo')->setTimeout(3600);

            self::addDdElement($form, $group, '', false);

        } catch (Zend_Form_Exception $e) {
            trigger_error($e->getMessage());
        }

        // Boutons : Valider et Annuler
        $form->setActions(true)->createSubmitButton('postDdNewVersion', array(
            'label' => 'Enregistrer',
            'class' => 'btn btn-sm btn-primary'
        ));
        $form->setActions(true)->createCancelButton('back', array(
            'label' => 'Annuler',
            'class' => 'btn btn-sm btn-default',
            'onclick' => "cancel()"));


        return $form;
    }


    public static function saveDataDescriptor(array $uploadsInfo, Episciences_Paper $paper): bool
    {

        if (!isset($uploadsInfo[Uploader::UPLOADED_FILES_KEY][self::DD_FILE_ELEMENT_NAME])) {
            return false;
        }

        /** @var File $ddFile */
        $ddFile = $uploadsInfo[Uploader::UPLOADED_FILES_KEY][self::DD_FILE_ELEMENT_NAME];
        $ddFile->setDocId($paper->getDocid());
        $ddFile->setSource();

        try {
            if ($ddFile->save()->getId()) {

                $dd = new DataDescriptor([
                    'uid' => Episciences_Auth::getUid(),
                    'fileid' => $ddFile->getId(),
                    'docid' => $ddFile->getDocid(),
                    'submission_date' => null,
                    'version' => (DataDescriptorManager::getLatestVersion($paper->getDocid()) + 1)
                ]);

                $dd->save();
                $dd->loadFile();
                /** @var Episciences_User $user */
                $user = Episciences_Auth::getUser();

                // paper log
                $logDetails = ['dd' => $dd->toArray(), 'file' => $dd->getFile()->toArray(), 'user' => ['fullname' => $user->getFullName()]];
                $action = $paper->isSoftware() ? Episciences_Paper_Logger::CODE_SWD_UPLOADED : Episciences_Paper_Logger::CODE_DD_UPLOADED;
                $paper->log($action, Episciences_Auth::getUid(), $logDetails);

            }
        } catch (Zend_Db_Adapter_Exception $e) {
            trigger_error($e->getMessage());
            return false;
        }

        return true;

    }

    public static function processBasicIdentifier(string &$identifier, $data): void
    {

        $identifier = trim($identifier);

        if (
            isset($data[Episciences_Repositories_CryptologyePrint_Hooks::UPDATE_DATETIME]) &&
            Episciences_Repositories_Common::getDateTimePattern($identifier) === '' // la présente soumission est une version spécifique, il n'est pas nécessaire d'ajouter le dateTime qui identifiera cette version
        ) {
            $identifier .= '/' . $data[Episciences_Repositories_CryptologyePrint_Hooks::UPDATE_DATETIME];
        }

    }

    /**
     * @param array $post
     * @return void
     * to prevent possible data corruption
     */

    public static function normalizeSubmissionParameters(array &$post): void
    {
        // todo Check both forms for the initial submission and new version
        // In some cases, the hidden field is used; in other cases, it is not.

        $key = 'search_doc';

        $post['h_repoId'] = (int)($post['h_repoId'] ?? 0);
        $post['h_version'] = (float)($post['h_version'] ?? 0);

        if (isset($post[$key]['docId'])) {
            $post[$key]['docId'] = $post['h_doc'] ?? '';
        }

        if (isset($post[$key]['repoId'])) {
            $post[$key]['repoId'] = $post['h_repoId'];
        }

        if (isset($post[$key]['version'])) {
            $post[$key]['version'] = $post['h_version'];
        }

        // données vérifiées (nettoyées si nécessaire) lors de la recherche du document
        $post[$key]['h_docId'] = $post['h_doc'] ?? '';
        $post[$key]['h_version'] = $post['h_version'];
        $post[$key]['h_repoId'] = $post['h_repoId'];
    }


    /**
     * @throws Ccsd_Error
     *
     */
    private static function handleError(): void
    {

        try {
            $translator = Ccsd_Tools::isFromCli() ? null : Zend_Registry::get('Zend_Translate');
        } catch (Zend_Exception $e) {
            Episciences_View_Helper_Log::log($e->getMessage());
            $translator = null;
        }

        if (!$translator) {
            $error = 'You can not submit this document, please check that this is a new version.';
        } else {
            $error = 'hookUnboundVersions: ' .
                $translator->translate("Vous ne pouvez pas soumettre ce document, veuillez vérifier qu'il s'agit bien d'une nouvelle version.");
        }
        throw new Ccsd_Error($error);

    }

    private static function addContext(Episciences_Paper $context, array &$parms = [],): void
    {
        $parms['context']['previousVersion'] = $context->getVersion();
    }

}
