<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Form;
use Zend_Locale;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * New rating deadline of a reviewer (updatedeadline, savenewdeadline): the dates allowed by the journal
 * are counted from the current deadline of the reviewer, not from today.
 */
final class AdministratepaperReviewerDeadlineTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int AID = 5;
    /** Far from today: a range counted from today would not contain it */
    private const string CURRENT_DEADLINE = '2020-01-01';

    private mixed $previousLocale = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        $registry = Zend_Registry::getInstance();
        $this->previousLocale = $registry->isRegistered('Zend_Locale') ? $registry->get('Zend_Locale') : null;
        $registry->set('Zend_Locale', new Zend_Locale('en_US'));
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }

        $this->givenJournal(['rating_deadline_min' => '1 day', 'rating_deadline_max' => '1 month']);
        // The journal is also looked up by its code
        $this->db->respondTo('/FROM `REVIEW` WHERE \(CODE = /', [['RVID' => RVID, 'CODE' => 'unittests', 'NAME' => 'Unit tests', 'STATUS' => 1]]);
        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', [[
            'ID' => self::AID,
            'RVID' => RVID,
            'ITEMID' => self::DOCID,
            'ITEM' => 'paper',
            'UID' => 77,
            'TMP_USER' => 1,
            'ROLEID' => Episciences_User_Assignment::ROLE_REVIEWER,
            'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
            'WHEN' => '2019-12-01 00:00:00',
            'DEADLINE' => self::CURRENT_DEADLINE . ' 00:00:00',
            'INVITATION_ID' => 3,
        ]]);
        $this->db->respondTo('/FROM `USER_TMP`/', [['ID' => 77, 'EMAIL' => 'reviewer@example.org', 'FIRSTNAME' => 'Ada', 'LASTNAME' => 'Lovelace', 'LANG' => 'en']]);
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => 99,
            'STATUS' => Episciences_Paper::STATUS_BEING_REVIEWED,
            'VERSION' => 1,
            'IDENTIFIER' => '0123.45678',
            'REPOID' => 2,
            'FLAG' => 'submitted',
            'WHEN' => '2019-11-01 00:00:00',
            'SUBMISSION_DATE' => '2019-11-01 00:00:00',
            'MODIFICATION_DATE' => '2019-11-01 00:00:00',
            'RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                . '<dc:title>Paper title</dc:title><dc:creator>Lovelace, Ada</dc:creator></oai_dc:dc></metadata></record>',
        ]]);
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        if ($this->previousLocale !== null) {
            Zend_Registry::set('Zend_Locale', $this->previousLocale);
        } else {
            Zend_Registry::getInstance()->offsetUnset('Zend_Locale');
        }
    }

    public function testDeadlineFormOffersTheDatesAroundTheCurrentDeadline(): void
    {
        // No mail template is loaded by the tests: the message of the form is left empty
        set_error_handler(static fn(): bool => true, E_DEPRECATED);
        try {
            $result = $this->dispatch(AdministratepaperController::class, 'updatedeadline', $this->xhrPostRequest([], false, ['aid' => (string)self::AID]));
        } finally {
            restore_error_handler();
        }

        $form = $result->view?->form;
        self::assertInstanceOf(Zend_Form::class, $form);
        $deadline = $form->getElement('deadline');
        self::assertNotNull($deadline);
        self::assertSame('2019-12-31', $deadline->getAttrib('attr-mindate'));
        self::assertSame('2020-02-01', $deadline->getAttrib('attr-maxdate'));
    }

    public function testNewDeadlineAfterTheAllowedRangeIsRefused(): void
    {
        $result = $this->dispatch(AdministratepaperController::class, 'savenewdeadline', $this->postRequest([
            'deadline' => '2020-03-01',
            'subject' => 'Deadline updated',
            'body' => 'New deadline',
        ], true, ['aid' => (string)self::AID]));

        $json = $result->json();
        self::assertIsArray($json);
        self::assertSame(0, $json['status']);
        self::assertIsString($json['message']);
        self::assertStringContainsString('antérieure', $json['message']);
        self::assertStringContainsString('2020', $json['message'], 'the last allowed date follows the current deadline');
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->inserts());
    }
}
