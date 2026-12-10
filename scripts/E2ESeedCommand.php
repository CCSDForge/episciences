<?php

declare(strict_types=1);

use Episciences\Section\SectionHasPapersException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Symfony Console command to seed deterministic test users and roles for Playwright E2E tests.
 *
 * With --reset, it also removes what previous E2E runs left in the journal: every paper submitted by
 * the E2E author (with its assignments and invitations), then every volume and section whose title
 * starts with E2E_TITLE_PREFIX, together with the rating grid of each removed volume.
 * Nothing else is touched: data that does not belong to the E2E accounts stays as it is, apart from the
 * journal settings the suite relies on (see applyJournalSettings()).
 */
#[AsCommand(name: 'app:e2e-seed', description: 'Seeds deterministic E2E test users with known credentials and roles.')]
class E2ESeedCommand extends Command
{
    /** Volumes and sections created by the E2E suite carry this title prefix */
    public const E2E_TITLE_PREFIX = 'E2E ';

    /** The E2E account that submits every paper of the suite */
    private const E2E_AUTHOR_USERNAME = 'e2e_author';

    protected function configure(): void
    {
        $this
            ->addOption('rvcode', null, InputOption::VALUE_OPTIONAL, 'Journal code for roles', 'dev')
            ->addOption('password', 'p', InputOption::VALUE_OPTIONAL, 'Fixed password for all generated users', 'password123')
            ->addOption('reset', null, InputOption::VALUE_NONE, 'Also remove the papers, volumes and sections left by previous E2E runs')
            ->addOption('coi', null, InputOption::VALUE_REQUIRED, 'Conflict of interest declaration: on or off', 'off')
            ->addOption('restore-settings', null, InputOption::VALUE_NONE, 'Restore journal settings backed up before E2E runs');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $rvcode = (string)$input->getOption('rvcode');
        $password = (string)$input->getOption('password');

        $io->title("Seeding Deterministic E2E Test Users for Journal '$rvcode'");

        // Bootstrap Episciences environment
        if (!defined('APPLICATION_PATH')) {
            define('APPLICATION_PATH', realpath(__DIR__ . '/../application'));
        }

        require_once __DIR__ . '/../public/const.php';
        require_once __DIR__ . '/../public/bdd_const.php';

        defineProtocol();
        defineSimpleConstants();
        defineSQLTableConstants();
        defineApplicationConstants();
        defineJournalConstants($rvcode);

        $libraries = [realpath(APPLICATION_PATH . '/../library')];
        set_include_path(implode(PATH_SEPARATOR, array_merge($libraries, [get_include_path()])));
        require_once 'Zend/Application.php';
        $application = new Zend_Application('development', APPLICATION_PATH . '/configs/application.ini');
        $application->bootstrap();

        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));

        $rvid = defined('RVID') ? RVID : 1;

        if ($input->getOption('restore-settings')) {
            $restored = $this->restoreJournalSettings($rvid);
            $io->success(sprintf('Restored %d journal setting(s) for journal %s (RVID %d).', $restored, $rvcode, $rvid));
            return Command::SUCCESS;
        }
        $ccsdUserMapper = new Ccsd_User_Models_UserMapper();

        $testUsers = [
            [
                'username'  => 'e2e_author',
                'email'     => 'e2e_author@example.org',
                'firstname' => 'E2E',
                'lastname'  => 'Author',
                'roles'     => [Episciences_Acl::ROLE_MEMBER],
            ],
            [
                'username'  => 'e2e_reviewer',
                'email'     => 'e2e_reviewer@example.org',
                'firstname' => 'E2E',
                'lastname'  => 'Reviewer',
                'roles'     => [Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER],
            ],
            [
                // Second reviewer, for the tests involving two reviewers of the same paper.
                // Its username must not contain "e2e_reviewer": the specs look reviewers up by username
                'username'  => 'e2e_referee',
                'email'     => 'e2e_referee@example.org',
                'firstname' => 'E2E',
                'lastname'  => 'Referee',
                'roles'     => [Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER],
            ],
            [
                'username'  => 'e2e_editor',
                'email'     => 'e2e_editor@example.org',
                'firstname' => 'E2E',
                'lastname'  => 'Editor',
                'roles'     => [Episciences_Acl::ROLE_EDITOR],
            ],
            [
                // Guest editor: may only manage the papers they are assigned to
                'username'  => 'e2e_guest_editor',
                'email'     => 'e2e_guest_editor@example.org',
                'firstname' => 'E2E',
                'lastname'  => 'GuestEditor',
                'roles'     => [Episciences_Acl::ROLE_GUEST_EDITOR],
            ],
            [
                'username'  => 'e2e_copyeditor',
                'email'     => 'e2e_copyeditor@example.org',
                'firstname' => 'E2E',
                'lastname'  => 'CopyEditor',
                'roles'     => [Episciences_Acl::ROLE_COPY_EDITOR],
            ],
            [
                'username'  => 'e2e_secretary',
                'email'     => 'e2e_secretary@example.org',
                'firstname' => 'E2E',
                'lastname'  => 'Secretary',
                'roles'     => [Episciences_Acl::ROLE_SECRETARY],
            ],
            [
                'username'  => 'e2e_admin',
                'email'     => 'e2e_admin@example.org',
                'firstname' => 'E2E',
                'lastname'  => 'Admin',
                'roles'     => [Episciences_Acl::ROLE_ADMIN, Episciences_Acl::ROLE_CHIEF_EDITOR],
            ],
        ];

        $results = [];

        foreach ($testUsers as $userData) {
            $username = $userData['username'];
            $email = $userData['email'];
            $firstname = $userData['firstname'];
            $lastname = $userData['lastname'];
            $roles = $userData['roles'];

            try {
                $existingCas = $ccsdUserMapper->findByUsernameIncludingInactive($username);

                if ($existingCas !== null) {
                    $uid = (int)$existingCas['UID'];
                    $user = new Episciences_User();
                    $user->find($uid);
                    $user->setUid($uid);
                    $user->setPassword($password);
                    $ccsdUserMapper->savePassword($user);

                    // Ensure roles for current journal
                    $user->saveNewRoles($uid, $roles, $rvid);
                    $results[] = [$username, implode(', ', $roles), $email, "Updated (UID $uid)"];
                } else {
                    $user = new Episciences_User();
                    $user->setUsername($username);
                    $user->setEmail($email);
                    $user->setFirstname($firstname);
                    $user->setLastname($lastname);
                    $user->setPassword($password);
                    $user->setValid(1);
                    $user->setIs_valid(1);

                    $user->save(false, true, $rvid);
                    $uid = $user->getUid();

                    if ($uid) {
                        $user->saveNewRoles($uid, $roles, $rvid);
                        $results[] = [$username, implode(', ', $roles), $email, "Created (UID $uid)"];
                    } else {
                        $results[] = [$username, implode(', ', $roles), $email, "Failed to retrieve UID"];
                    }
                }
            } catch (\Exception $e) {
                $results[] = [$username, implode(', ', $roles), $email, "Error: " . $e->getMessage()];
            }
        }

        $io->table(['Username', 'Roles', 'Email', 'Status'], $results);

        $coi = (string)$input->getOption('coi');

        if (!in_array($coi, ['on', 'off'], true)) {
            $io->error('--coi must be "on" or "off"');
            return Command::INVALID;
        }

        $this->applyJournalSettings($rvid, $coi === 'on');

        if ($input->getOption('reset')) {
            $this->resetJournalData($io, $rvid);
        }

        $io->success("E2E seed finished. All test user passwords are: $password");

        return Command::SUCCESS;
    }

    private const SETTING_BACKUP_PREFIX = '_e2e_backup_';
    /** Marks a setting the journal did not have before the seed: the teardown deletes it */
    private const string SETTING_ABSENT_PREFIX = '_e2e_absent_';

    /**
     * @return array<string, string>
     */
    private function getRequiredSettings(bool $isCoiEnabled): array
    {
        return [
            // The suite runs with and without the conflict of interest declaration (E2E_COI)
            Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => $isCoiEnabled ? '1' : '',
            // Reviewers can send messages to the author: the rating page then holds one more editor
            Episciences_Review::SETTING_REVIEWERS_CAN_COMMENT_ARTICLES => '1',
            // A paper needs a completed review before it can be accepted, published or sent back for revision
            Episciences_Review::SETTING_REQUIRED_REVIEWERS => '1',
            // Author editor choice must not be mandatory during E2E submissions
            Episciences_Review::SETTING_CAN_PICK_EDITOR => '',
            // Section choice is optional (1) so submissions without section do not get blocked
            Episciences_Review::SETTING_CAN_PICK_SECTION => '1',
            // A revision request must not wait for a deadline the decision helpers do not fill in
            Episciences_Review::SETTING_TO_REQUIRE_REVISION_DEADLINE => '0',
            // Editors may read and manage the papers they are not assigned to: the access control specs rely on it
            Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '0',
            // The settings form only accepts absolute http(s) URLs: a legacy relative value would make
            // every save of the journal settings fail
            Episciences_Review::SETTING_CONTACT_JOURNAL => 'https://www.episciences.org/contact/',
            Episciences_Review::SETTING_JOURNAL_NOTICE => 'https://portal.issn.org/',
        ];
    }

    /**
     * Backs up initial settings and applies the ones the suite relies on.
     */
    private function applyJournalSettings(int $rvid, bool $isCoiEnabled): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $requiredSettings = $this->getRequiredSettings($isCoiEnabled);

        // Backup current setting values if not already backed up
        foreach (array_keys($requiredSettings) as $setting) {
            $backupKey = self::SETTING_BACKUP_PREFIX . $setting;
            $absentKey = self::SETTING_ABSENT_PREFIX . $setting;
            $hasBackup = (bool)$db->fetchOne(
                'SELECT 1 FROM ' . T_REVIEW_SETTINGS . ' WHERE RVID = ? AND SETTING IN (?, ?)',
                [$rvid, $backupKey, $absentKey]
            );

            if (!$hasBackup) {
                $currentValue = $db->fetchOne(
                    'SELECT VALUE FROM ' . T_REVIEW_SETTINGS . ' WHERE RVID = ? AND SETTING = ?',
                    [$rvid, $setting]
                );
                $db->insert(T_REVIEW_SETTINGS, [
                    'RVID' => $rvid,
                    'SETTING' => $currentValue === false ? $absentKey : $backupKey,
                    'VALUE' => $currentValue === false ? '' : $currentValue,
                ]);
            }
        }

        foreach ($requiredSettings as $setting => $value) {
            $db->query(
                'INSERT INTO ' . T_REVIEW_SETTINGS . ' (RVID, SETTING, VALUE) VALUES (?, ?, ?) AS new_row'
                . ' ON DUPLICATE KEY UPDATE VALUE = new_row.VALUE',
                [$rvid, $setting, $value]
            );
        }
    }

    /**
     * Restores journal settings from the backup created by applyJournalSettings().
     */
    private function restoreJournalSettings(int $rvid): int
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $prefix = self::SETTING_BACKUP_PREFIX;
        $select = $db->select()
            ->from(T_REVIEW_SETTINGS, ['SETTING', 'VALUE'])
            ->where('RVID = ?', $rvid)
            ->where('SETTING LIKE ?', $prefix . '%');

        $backups = $db->fetchAll($select);
        $restoredCount = 0;

        foreach ($backups as $row) {
            $originalSetting = substr($row['SETTING'], strlen($prefix));
            $db->query(
                'INSERT INTO ' . T_REVIEW_SETTINGS . ' (RVID, SETTING, VALUE) VALUES (?, ?, ?) AS new_row'
                . ' ON DUPLICATE KEY UPDATE VALUE = new_row.VALUE',
                [$rvid, $originalSetting, $row['VALUE']]
            );
            $db->delete(T_REVIEW_SETTINGS, [
                'RVID = ?' => $rvid,
                'SETTING = ?' => $row['SETTING'],
            ]);
            $restoredCount++;
        }

        return $restoredCount + $this->deleteSettingsAddedBySeed($rvid);
    }

    /**
     * Deletes the settings the journal did not have before applyJournalSettings(), with their marker.
     */
    private function deleteSettingsAddedBySeed(int $rvid): int
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if ($db === null) {
            return 0;
        }
        $prefix = self::SETTING_ABSENT_PREFIX;
        $markers = $db->fetchCol(
            $db->select()
                ->from(T_REVIEW_SETTINGS, ['SETTING'])
                ->where('RVID = ?', $rvid)
                ->where('SETTING LIKE ?', addcslashes($prefix, '_%') . '%')
        );

        foreach ($markers as $marker) {
            $db->delete(T_REVIEW_SETTINGS, [
                'RVID = ?' => $rvid,
                'SETTING IN (?)' => [$marker, substr($marker, strlen($prefix))],
            ]);
        }

        return count($markers);
    }

    /**
     * Removes the papers, volumes and sections left in the journal by previous E2E runs.
     */
    private function resetJournalData(SymfonyStyle $io, int $rvid): void
    {
        $authorUid = $this->findE2eAuthorUid();
        $deletedPapers = $authorUid === null ? 0 : $this->deleteE2ePapers($authorUid, $rvid);
        $deletedVolumes = $this->deleteE2eVolumes($rvid);
        $deletedSections = $this->deleteE2eSections($rvid);

        $io->writeln(sprintf(
            'Reset: %d paper(s), %d volume(s) and %d section(s) left by previous E2E runs removed.',
            $deletedPapers,
            $deletedVolumes,
            $deletedSections
        ));
    }

    private function findE2eAuthorUid(): ?int
    {
        $account = (new Ccsd_User_Models_UserMapper())->findByUsernameIncludingInactive(self::E2E_AUTHOR_USERNAME);

        return $account === null ? null : (int)$account['UID'];
    }

    /**
     * Deletes every version of every paper submitted by the E2E author in the journal.
     */
    private function deleteE2ePapers(int $authorUid, int $rvid): int
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $docIds = $db->fetchCol(
            $db->select()->from(T_PAPERS, ['DOCID'])->where('UID = ?', $authorUid)->where('RVID = ?', $rvid)
        );

        $deleted = 0;

        foreach ($docIds as $docId) {
            if (Episciences_PapersManager::delete((int)$docId)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Deletes the E2E volumes and their rating grids. A volume that still holds papers is kept.
     */
    private function deleteE2eVolumes(int $rvid): int
    {
        $deleted = 0;

        foreach ($this->findE2eItemIds(T_VOLUMES, 'VID', $rvid) as $vid) {
            ob_start(); // VolumesManager::delete() echoes its refusal message
            $isDeleted = Episciences_VolumesManager::delete($vid);
            ob_end_clean();

            if (!$isDeleted) {
                continue;
            }

            $deleted++;
            $gridFile = 'grid_' . $vid . '.xml';

            if (Episciences_GridsManager::gridExists($gridFile)) {
                Episciences_GridsManager::delete($gridFile);
            }
        }

        return $deleted;
    }

    private function deleteE2eSections(int $rvid): int
    {
        $deleted = 0;

        foreach ($this->findE2eItemIds(T_SECTIONS, 'SID', $rvid) as $sid) {
            try {
                if (Episciences_SectionsManager::delete($sid)) {
                    $deleted++;
                }
            } catch (SectionHasPapersException) {
                // Papers of other accounts were moved into it: the section is kept
            }
        }

        return $deleted;
    }

    /**
     * @return int[] identifiers of the volumes or sections whose English title starts with E2E_TITLE_PREFIX
     */
    private function findE2eItemIds(string $table, string $idColumn, int $rvid): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()
            ->from($table, [$idColumn])
            ->where('RVID = ?', $rvid)
            ->where("JSON_UNQUOTE(JSON_EXTRACT(titles, '$.en')) LIKE ?", self::E2E_TITLE_PREFIX . '%');

        return array_map('intval', $db->fetchCol($select));
    }
}
