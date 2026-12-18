<?php

use Ccsd\Auth\AdapterFactory;
use Episciences\Altcha\ChallengeHelper;
use Episciences\AppRegistry;
use Episciences\Http\PositiveId;
use Episciences\Maintenance\ReadOnlyMode;
use Episciences\Security\AccessLog;
use Episciences\Trait\LocaleByCookieTrait;
use Episciences\User\AccountActivationMailer;
use Episciences\User\AccountMutationPolicy;
use Episciences\User\AccountManagementPolicy;
use Episciences\User\EmailChangeAccounts;
use Episciences\User\EmailChangeMailer;
use Episciences\User\EmailChangeService;
use Episciences\User\EmailChangeStatus;
use Episciences\User\EmailPolicy;
use Episciences\User\Form\AccountFieldsAccessibility;
use Episciences\User\Form\AccountFormAssets;
use Episciences\User\Form\NewPasswordFields;
use Episciences\User\ImpersonationPolicy;
use Episciences\User\PasswordChangeMailer;
use Episciences\User\ProfileAccess;
use Episciences\User\ProfileCompletionReturn;
use Episciences\User\SuLogger;
use Episciences\Trait\UrlBuilder;
use Episciences\User\Token\AccountToken;
use Episciences\User\Token\AccountTokenRepository;
use Episciences\User\Token\TokenPurpose;
use Episciences\User\Validate\EmailAvailability;
use Monolog\Level;


class UserDefaultController extends Episciences_Controller_Action
{
    use LocaleByCookieTrait;
    use UrlBuilder;

    public const SUCCESS = 'success';
    public const ERROR = 'error';

    public const DEFAULT_IMG_PATH = '/../public/img/user.svg';
    private const ERROR_ERROR_PHTML = 'error/error.phtml';
    private const IMAGE_SVG_XML = 'image/svg+xml';
    // User images may be SVG served from the application origin: forbid any active content
    private const SVG_CSP = "default-src 'none'; style-src 'unsafe-inline'; sandbox";
    /** Seconds an e-mail change link page can stay open before its button is clicked (anti-CSRF token lifetime) */
    private const EMAIL_CHANGE_FORM_TIMEOUT = 3600;
    /** Tokens accepted by the password reset page */
    private const PASSWORD_TOKEN_PURPOSES = [TokenPurpose::PASSWORD_RESET, TokenPurpose::ACCOUNT_SETUP];
    /**
     * Links revoked when the password changes: the password links, now useless, and a pending e-mail change, which
     * the notice to the current address advises to stop by changing the password
     */
    private const REVOKED_ON_PASSWORD_CHANGE = [
        TokenPurpose::PASSWORD_RESET,
        TokenPurpose::ACCOUNT_SETUP,
        TokenPurpose::EMAIL_CHANGE,
        TokenPurpose::EMAIL_CHANGE_CANCEL,
    ];
    private const ACCOUNT_ACTIVATED_MESSAGE = "Votre compte est activé. Si vous ne connaissez pas votre mot de passe, utilisez la procédure « Mot de passe oublié »";

    private ?AccountTokenRepository $accountTokenRepository = null;

    public function indexAction(): void
    {
        $this->renderScript('index/submenu.phtml');
    }


    /**
     * View a user profile: another account addressed by its UUID (never by its UID), or one's own.
     *
     * A malformed UUID, an unknown account and a profile the visitor may not see get the same 404
     * page, as do the former /user/view/userid/N links.
     * @throws Zend_Db_Statement_Exception
     * @throws Exception
     */
    public function viewAction(): void
    {
        $request = $this->getRequest();
        $response = $this->getResponse();
        // The UUID must not leave the site with the links of the profile (web sites, social networks)
        $response->setHeader('Referrer-Policy', 'same-origin', true);

        if ($this->isOtherProfileRequested($request)) {
            $user = $this->findViewableProfile($request->getParam('uuid'));

            if ($user === null) {
                $this->renderUnavailableProfile();
                return;
            }

            if (!ProfileAccess::current()->isPublicProfile((int)$user->getUid())) {
                $response->setHeader('X-Robots-Tag', 'noindex', true);
            }
        } elseif (Episciences_Auth::isLogged()) {
            $user = Episciences_Auth::getInstance()->getIdentity();
            $response->setHeader('X-Robots-Tag', 'noindex', true);
        } else {
            $this->view->message = "Vous n'êtes pas connecté";
            $this->view->showLoginLinks = true;
            $this->renderScript(self::ERROR_ERROR_PHTML);
            return;
        }

        $this->view->user = $this->profileData($user);
    }

    /**
     * Profile card shown in a dialog by public/js/user/profile-dialog.js: an HTML fragment, without
     * layout. Same access rules as viewAction(); any refusal is an empty 404.
     * @throws Zend_Db_Statement_Exception
     * @throws Exception
     */
    public function cardAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $response = $this->getResponse()
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setHeader('Referrer-Policy', 'same-origin', true)
            ->setHeader('X-Robots-Tag', 'noindex', true);

        if (!$this->getRequest()->isGet() && !$this->getRequest()->isHead()) {
            $this->_helper->viewRenderer->setNoRender(true);
            $response->setHttpResponseCode(405)->setHeader('Allow', 'GET, HEAD', true);
            return;
        }

        $user = $this->findViewableProfile($this->getRequest()->getParam('uuid'));

        if ($user === null) {
            $this->_helper->viewRenderer->setNoRender(true);
            $response->setHttpResponseCode(404);
            return;
        }

        $this->view->user = $this->profileData($user);
        $this->renderScript('user/profile_card.phtml');
    }

    /**
     * Whether another profile than one's own is asked for: by UUID, or by the former "userid"
     * parameter (path segment, query string or POST), which is no longer resolved.
     */
    private function isOtherProfileRequested(Zend_Controller_Request_Abstract $request): bool
    {
        return $request->getParam('uuid') !== null || $request->getParam('userid') !== null;
    }

    /**
     * The account addressed by $uuid when the visitor may see it.
     * @throws Zend_Db_Statement_Exception
     */
    private function findViewableProfile(mixed $uuid): ?Episciences_User
    {
        $uid = ProfileAccess::current()->resolveViewableUid($uuid);

        return $uid === null ? null : $this->loadProfile($uid);
    }

    /**
     * The account $uid with its CAS data, null when it has no local data.
     * @throws Zend_Db_Statement_Exception
     */
    protected function loadProfile(int $uid): ?Episciences_User
    {
        $user = new Episciences_User();
        if (count($user->find($uid)) === 0) {
            return null;
        }
        (new Ccsd_User_Models_UserMapper())->find($uid, $user);

        return $user;
    }

    /**
     * @return array<string, mixed>
     * @throws Zend_Db_Statement_Exception
     */
    private function profileData(Episciences_User $user): array
    {
        $identity = $user->toArray();
        $identity['editorSections'] = null;
        $user->loadRoles();

        if ($user->isChiefEditor() || $user->isEditor() || $user->isGuestEditor()) {
            $sections = (new Episciences_Editor(['UID' => $user->getUid()]))->getAssignedSections();
            if ($sections) {
                $identity['editorSections'] = $sections;
            }
        }

        return $identity;
    }

    private function renderUnavailableProfile(): void
    {
        $this->getResponse()
            ->setHttpResponseCode(404)
            ->setHeader('X-Robots-Tag', 'noindex', true);
        $this->renderScript('user/profile_unavailable.phtml');
    }


    /**
     * sign in an admin as another user
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Session_Exception
     */
    public function suAction(): void
    {
        $this->_helper->viewRenderer->setNoRender();
        $this->_helper->getHelper('layout')->disableLayout();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$this->isSwitchUserRequestValid($request)) {
            $this->_helper->FlashMessenger->setNamespace('danger')->addMessage(
                Zend_Registry::get('Zend_Translate')->translate('Action non autorisée.')
            );
            $this->_helper->redirector('list', 'user', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        $uidFrom = (int)Episciences_Auth::getUid();
        // Captured before the switch: the roles the session is initiated with
        $fromRoles = Episciences_Auth::getRoles();
        $rawUidToSu = $request->getPost('uid');
        // Bounded to the `user_su_log.to_uid` column (int unsigned)
        $uidToSu = filter_var($rawUidToSu, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]);
        $audit = SuLogger::requestContext($request);

        if (!ImpersonationPolicy::hasPrivilege($fromRoles, (int)RVID)) {
            $details = $audit['details'];
            if ($uidToSu === false) {
                // An invalid target is kept as sent, the denial must not be lost
                $details['requested_uid'] = substr(is_scalar($rawUidToSu) ? (string)$rawUidToSu : gettype($rawUidToSu), 0, 64);
            }
            SuLogger::log(
                $uidFrom,
                $uidToSu === false ? 0 : $uidToSu,
                SuLogger::ACTION_DENIED,
                (int)RVID,
                ImpersonationPolicy::DENIED_INSUFFICIENT_PRIVILEGES,
                $audit['ipAddress'],
                $audit['userAgent'],
                session_id() ?: null,
                $details
            );
            $this->_helper->FlashMessenger->setNamespace('danger')->addMessage(
                Zend_Registry::get('Zend_Translate')->translate("Vous n'avez pas les privilèges requis pour accéder à cette page.")
            );
            $this->_helper->redirector('list', 'user', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        // Checks uid
        if ($uidToSu === false) {
            $this->_helper->FlashMessenger->setNamespace('danger')->addMessage("Cet identifiant n'est pas valide.");
            $this->redirect($this->view->url(['controller' => 'user', 'action' => 'list'], null, true));
            return;
        }

        $user = new Episciences_User();
        $res = $user->find($uidToSu);

        if (empty($res)) {
            $this->_helper->FlashMessenger->setNamespace('danger')->addMessage("Ce compte n'existe pas.");
            $this->redirect($this->view->url(['controller' => 'user', 'action' => 'list'], null, true));
            return;
        }

        $decision = ImpersonationPolicy::evaluate(
            $fromRoles,
            (int)RVID,
            $uidFrom,
            $uidToSu,
            $user->getRoles((int)RVID) ?? [],
            $user->hasRoles($uidToSu, (int)RVID),
            Episciences_Auth::isImpersonating()
        );

        if ($decision !== ImpersonationPolicy::ALLOWED) {
            SuLogger::log(
                $uidFrom,
                $uidToSu,
                SuLogger::ACTION_DENIED,
                (int)RVID,
                $decision,
                $audit['ipAddress'],
                $audit['userAgent'],
                session_id() ?: null,
                $audit['details']
            );

            $messages = [
                ImpersonationPolicy::DENIED_ALREADY_IMPERSONATING => "Vous ne pouvez pas changer d'utilisateur lorsque vous êtes déjà sous une identité de substitution.",
                ImpersonationPolicy::DENIED_SELF_TARGET => "Vous ne pouvez pas basculer vers votre propre compte.",
                ImpersonationPolicy::DENIED_TARGET_NOT_IN_JOURNAL => "Ce compte n'a aucun rôle dans cette revue.",
                ImpersonationPolicy::DENIED_ESCALATION => "Vous n'avez pas les privilèges requis pour accéder à ce compte.",
            ];

            $this->_helper->FlashMessenger->setNamespace('danger')->addMessage(
                Zend_Registry::get('Zend_Translate')->translate($messages[$decision] ?? 'Action non autorisée.')
            );

            $redirectAction = ($decision === ImpersonationPolicy::DENIED_ALREADY_IMPERSONATING) ? 'dashboard' : 'list';
            $this->_helper->redirector($redirectAction, 'user', null, [PREFIX_ROUTE => RVCODE]);

            return;
        }

        $this->synchroniseLocalUserFromCasIfNecessary($user);

        if (!$this->startAuditedImpersonation($user, $uidFrom, $fromRoles, $audit)) {
            $this->_helper->FlashMessenger->setNamespace('danger')->addMessage(
                Zend_Registry::get('Zend_Translate')->translate("Le changement d'utilisateur n'a pas pu être enregistré dans le journal d'audit : il a été refusé.")
            );
            $this->redirect($this->view->url(['controller' => 'user', 'action' => 'list'], null, true));
            return;
        }

        $this->_helper->FlashMessenger->setNamespace('success')->addMessage(
            Zend_Registry::get('Zend_Translate')->translate("Vous êtes connecté en tant que : ") . $user->getScreenName()
        );

        // Transparency and accountability flash notice
        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_WARNING)->addMessage(
            Zend_Registry::get('Zend_Translate')->translate(
                "Pour des raisons de sécurité et de traçabilité, cette session de changement d'identité est enregistrée (votre compte, le compte cible, la revue, votre adresse IP, votre navigateur et l'horodatage). Conformément aux règles de sécurité, vous ne pouvez pas modifier le compte de cet utilisateur."
            )
        );

        $this->redirect($this->view->url(['controller' => 'user', 'action' => 'dashboard', 'lang' => Episciences_Auth::getLangueid()], null, true));
    }

    /**
     * Terminate an active impersonation session and restore the original authenticated user.
     * @throws Zend_Session_Exception
     */
    public function unsuAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$this->isSwitchUserRequestValid($request) || !Episciences_Auth::isImpersonating()) {
            $this->_helper->redirector('dashboard', 'user', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        $impersonatedUid = (int)Episciences_Auth::getUid();
        // Session id of the impersonation, as logged by the GRANTED event
        $sessionId = session_id() ?: null;

        $originalUser = Episciences_Auth::endImpersonation();

        if ($originalUser === null) {
            // Unbound switch user state: the identity has been cleared, close the session
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_WARNING)->addMessage(
                Zend_Registry::get('Zend_Translate')->translate("La session de changement d'utilisateur n'a pas pu être vérifiée : vous avez été déconnecté.")
            );
            $this->_helper->redirector('logout', 'user', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        Zend_Session::regenerateId();

        $audit = SuLogger::requestContext($request);
        SuLogger::log(
            fromUid: (int)$originalUser->getUid(),
            toUid: $impersonatedUid,
            action: SuLogger::ACTION_UNSU,
            rvid: (int)RVID,
            ipAddress: $audit['ipAddress'],
            userAgent: $audit['userAgent'],
            sessionId: $sessionId,
            details: $audit['details']
        );

        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_SUCCESS)->addMessage(
            sprintf(
                Zend_Registry::get('Zend_Translate')->translate("Vous avez repris votre compte principal (%s)."),
                $originalUser->getScreenName()
            )
        );

        $this->redirect($this->view->url(['controller' => 'user', 'action' => 'dashboard', 'lang' => Episciences_Auth::getLangueid()], null, true));
    }

    /**
     * Switches the session to the target user once the GRANTED event is recorded:
     * a switch user that cannot be audited is not granted.
     *
     * @param list<string> $fromRoles Roles of the initiator, captured before the switch
     * @param array{ipAddress: ?string, userAgent: ?string, details: array<string, string>} $audit
     */
    private function startAuditedImpersonation(Episciences_User $target, int $uidFrom, array $fromRoles, array $audit): bool
    {
        Zend_Session::regenerateId();

        // Logged with the new session id, shared with the matching UNSU event
        $isLogged = SuLogger::log(
            $uidFrom,
            (int)$target->getUid(),
            SuLogger::ACTION_GRANTED,
            (int)RVID,
            null,
            $audit['ipAddress'],
            $audit['userAgent'],
            session_id() ?: null,
            ['from_roles' => $fromRoles] + $audit['details']
        );

        if (!$isLogged) {
            return false;
        }

        Episciences_Auth::startImpersonation($target);

        return true;
    }

    /**
     * A logout closes the switch user session too: it is recorded as its end,
     * except in read-only maintenance mode, where logging out must not write to the database.
     */
    private function logSwitchUserEndOnLogout(): void
    {
        if (ReadOnlyMode::isEnabled() || !Episciences_Auth::isImpersonating()) {
            return;
        }

        $originalUser = Episciences_Auth::getOriginalIdentity();
        $impersonatedUid = (int)Episciences_Auth::getUid();

        // An unbound stack gives no trusted initiator
        if ($originalUser === null || (int)$originalUser->getUid() === $impersonatedUid) {
            return;
        }

        $audit = SuLogger::requestContext($this->getRequest());
        SuLogger::log(
            fromUid: (int)$originalUser->getUid(),
            toUid: $impersonatedUid,
            action: SuLogger::ACTION_UNSU,
            rvid: (int)RVID,
            reason: SuLogger::REASON_LOGOUT,
            ipAddress: $audit['ipAddress'],
            userAgent: $audit['userAgent'],
            sessionId: session_id() ?: null,
            details: $audit['details']
        );
    }

    /**
     * Switching identity changes the session: only accept a POST carrying the session request token.
     */
    private function isSwitchUserRequestValid(Zend_Controller_Request_Http $request): bool
    {
        return $request->isPost() && Episciences_Csrf_Helper::validateRequestToken($request);
    }

    /**
     * The submitted login, only when it names an existing account: an unknown value may be a password
     * typed in the wrong field, and must not end up in the security log.
     */
    protected function knownUsername(mixed $username): ?string
    {
        if (!is_string($username)) {
            return null;
        }

        // Same trimming as the MySQL authentication adapter
        $username = trim(str_replace("\xC2\xA0", ' ', $username));
        if ($username === '') {
            return null;
        }

        try {
            return $this->getUserMapper()->usernameExists($username) ? $username : null;
        } catch (Exception) {
            return null;
        }
    }

    /**
     * Parameters of the login URL: the URL path and query only (route first, as getParam() reads them), never
     * the posted credentials, nor the CAS ticket, already used once back from the CAS server
     *
     * @return array<string, mixed>
     */
    private function loginUrlParams(): array
    {
        $params = array_merge($this->getRequest()->getQuery(), $this->getRequest()->getUserParams());
        unset($params['ticket']);

        return array_filter($params, static fn($value): bool => is_scalar($value));
    }

    /**
     * Parameters of the login URL meant for the page to return to: the URL path and query only, never the
     * posted credentials, nor the routing and CAS ones
     *
     * @return array<string, mixed>
     */
    protected function forwardedUrlParams(): array
    {
        $params = $this->loginUrlParams();
        unset(
            $params['forward-controller'],
            $params['forward-action'],
            $params['controller'],
            $params['action'],
            $params['module'],
            $params[PREFIX_ROUTE]
        );

        return $params;
    }

    /**
     * Authentication adapter of the configuration, CAS by default
     */
    protected function loginAdapter(): \Ccsd\Auth\Adapter\Mysql|Ccsd_Auth_Adapter_CasAbstract
    {
        $adapterType = defined('EPISCIENCES_AUTH_ADAPTER_NAME') ? EPISCIENCES_AUTH_ADAPTER_NAME : 'CAS';

        // Special case for LemonLDAP (uses custom class outside Factory)
        if ($adapterType === 'LemonLDAP') {
            return new Episciences_Auth_Adapter_LmLDAP_Protocol_Cas();
        }

        // Use Factory for standard adapters (CAS, MYSQL)
        return AdapterFactory::getTypedAdapter($adapterType);
    }

    /**
     *   Login utilisateur
     *   Après login redirige :
     *   - sur la page de modification de compte si pas de champs Application Episciences
     *   - sur la page de destination envoyé en paramètre à CAS
     *   - sur le compte utilisateur si pas de page de destination envoyé en
     *   paramètre à CAS
     * @return void
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Session_Exception
     */
    public function loginAction(): void
    {
        $localUser = new Episciences_User();

        $adapter = $this->loginAdapter();

        $adapter->setIdentityStructure($localUser);
        // CAS adapters: the URL the CAS server sends the user back to
        $adapter->setServiceURL($this->loginUrlParams());

        // Call pre_auth to handle form display or credential storage
        // Returns false if form was displayed (stops execution), true or null to continue
        $preAuthResult = $adapter->pre_auth($this);
        if ($preAuthResult === false) {
            return; // Form was displayed, stop here
        }

        $result = Episciences_Auth::getInstance()->authenticate($adapter);


        switch ($result->getCode()) {

            case Zend_Auth_Result::FAILURE:
            case Zend_Auth_Result::FAILURE_CREDENTIAL_INVALID:
            case Zend_Auth_Result::FAILURE_IDENTITY_NOT_FOUND:
                AccessLog::denied(AccessLog::LOGIN_FAILED, '', [
                    'result_code' => $result->getCode(),
                    'adapter' => get_class($adapter),
                    // Read as the MySQL adapter does (posted login form only); the other adapters
                    // (CAS) check the credentials on their own server, never with this parameter
                    'username' => $adapter instanceof \Ccsd\Auth\Adapter\Mysql
                        ? $this->knownUsername($this->getRequest()->getPost('username'))
                        : null,
                ]);
                // For MySQL adapter, redisplay login form with error message
                if ($adapter instanceof \Ccsd\Auth\Adapter\Mysql) {
                    $form = new \Ccsd_User_Form_Login();
                    $form->setAction($this->view->url());
                    $form->setActions(true)->createSubmitButton("Connexion");

                    // Add error message using Zend_Translate
                    $translate = Zend_Registry::get('Zend_Translate');
                    $form->getElement('username')->addError(
                        $translate->translate("Identifiants invalides ou compte non validé")
                    );

                    $this->view->form = $form;
                    $this->renderScript('user/login.phtml');
                    return;
                } else {
                    // For other adapters (CAS, etc.), show generic error
                    $this->view->message = "Erreur d'authentification";
                    $this->view->description = "L'authentification a échoué";
                    $this->renderScript(self::ERROR_ERROR_PHTML);
                }
                break;

            case Zend_Auth_Result::SUCCESS:

                Zend_Session::regenerateId();

                // A new login never inherits a switch user state left in the session
                Episciences_Auth::clearImpersonation();

                // Instance singleton de Episciences_Auth
                $auth = Episciences_Auth::getInstance();

                if ($auth->hasIdentity()) {
                    /* @var $identity Episciences_User */
                    $identity = $auth->getIdentity();

                    Episciences_Auth::incrementPhotoVersion();

                    // Chargement des rôles
                    $identity->load();
                } else {
                    throw new Zend_Exception("No identity");
                }

                $localUser->hasLocalData(Episciences_Auth::getUid());

                if ($localUser->getHasAccountData() === true) {
                    $localUser->find(Episciences_Auth::getUid());
                    $this->setLocaleCookie(Episciences_Auth::getLangueid());
                    $this->synchroniseLocalUserFromCasIfNecessary($localUser);

                    try {
                        if (!$localUser->hasRoles($localUser->getUid()) && !$localUser->saveNewRoles($localUser->getUid())) {
                            trigger_error(sprintf('Profile #%s [rvCode = %s] not identified.', $localUser->getUid(), RVCODE), E_USER_WARNING);
                            $this->view->message = 'Actuellement connecté en tant que :';
                            $this->view->description = 'Profil non identifié !';
                            $this->renderScript(self::ERROR_ERROR_PHTML);
                            return;
                        }
                    } catch (Zend_Db_Statement_Exception $e) {
                        trigger_error($e->getMessage());
                    }

                } else {
                    $localUser->setScreenName();
                }

                $adapter->setIdentityStructure($localUser);

                // pas de données dans la table de Episciences, formulaire pour
                // compléter données utilisateur
                if ($localUser->getHasAccountData() === false) {
                    $action = $this->sanitizeForwardRouteSegment($this->getRequest()->getParam('forward-action', 'edit'), 'edit');
                    $controller = $this->sanitizeForwardRouteSegment($this->getRequest()->getParam('forward-controller', 'user'), 'user');

                    if ($this->getRequest()->getParam('forward-controller') === null) {
                        $this->redirect($this->url(['controller' => $controller, 'action' => $action]));
                        return;
                    }

                    // the parameters of the return page are kept (e.g. the invitation id and its link token)
                    $this->redirect($this->view->url(
                        ['controller' => $controller, 'action' => $action] + $this->forwardedUrlParams(),
                        null,
                        true
                    ));
                    return;
                }

                // controller de retour existe
                if (null !== $this->_request->getParam('forward-controller') && $this->_request->getParam('forward-action') !== 'logoutfromcas') {

                    // action existe
                    if (null !== $this->_request->getParam('forward-action')) {

                        // parameters of the return page only
                        $params = $this->forwardedUrlParams();

                        $params['controller'] = $this->sanitizeForwardRouteSegment($this->_request->getParam('forward-controller'), 'user');
                        $params['action'] = $this->sanitizeForwardRouteSegment($this->_request->getParam('forward-action'), 'dashboard');

                        if ($params['action'] === 'lostpassword' || $params['action'] === 'resetpassword') {
                            $uri = $this->view->url(['controller' => 'user', 'action' => 'dashboard'], null, true);
                        } else {
                            $uri = $this->view->url($params, null, true);
                        }
                    } else {
                        // pas d'action
                        $uri = $this->view->url([
                            'controller' => $this->sanitizeForwardRouteSegment($this->_request->getParam('forward-controller'), 'user')
                        ], null, true);
                    }
                    $this->redirect($uri);
                    return;
                }

                // si pas de controller défini pour le retour
                $this->redirect($this->view->url([
                    'controller' => 'user',
                    'action' => 'dashboard'
                ], null, true));
        }
    }

    /**
     * User logout
     * @return void
     */
    public function logoutAction(): void
    {
        $this->logSwitchUserEndOnLogout();
        Episciences_Auth::clearImpersonation();

        $urlParams = ['controller' => 'user', 'action' => 'logoutfromcas'];

        if ($this->getParam('reason') == 'passwordupdated') {
            $urlParams = array_merge($urlParams, ['reason' => 'passwordupdated']);
        }

        if (Episciences_Auth::isLogged()) {
            $urlParams = array_merge($urlParams, ['lang' => Episciences_Auth::getLangueid()]);
        }

        // Build the return URL from the configured application base, not from the
        // incoming request host. self::buildBaseUrl() (no path prefix) is used rather than
        // APPLICATION_URL because APPLICATION_URL already embeds PREFIX_URL (the review code)
        // on manager deployments, and $this->view->url() also prefixes its output with
        // PREFIX_URL - concatenating both would duplicate the review code in the URL.
        $url = self::buildBaseUrl() . $this->view->url($urlParams);

        $auth = null;
        $adapterName = strtoupper(defined('EPISCIENCES_AUTH_ADAPTER_NAME') ? (string)EPISCIENCES_AUTH_ADAPTER_NAME : 'CAS');

        if ($adapterName === 'LEMONLDAP') {
            $auth = new Episciences_Auth_Adapter_LmLDAP_Protocol_Cas();
        } elseif ($adapterName === 'MYSQL') {
            Episciences_Auth::getInstance()->clearIdentity();
            $this->redirect($url);
            return;
        } else {
            $auth = new Ccsd_Auth_Adapter_Cas();
        }

        if (!$auth) {
            die($adapterName . ' User authentication: the development of this feature is still in process');
        }

        $auth->logout($url);
    }

    /**
     * lands here after CAS user logout
     * check if logout was succesful
     */
    public function logoutfromcasAction()
    {
        if (Episciences_Auth::isLogged()) {
            $this->view->message = Ccsd_User_Models_User::LOGOUT_FAILURE;
        } else {
            $this->view->message = Ccsd_User_Models_User::LOGOUT_SUCCESS;
            if ($this->getParam('reason') == 'passwordupdated') {
                $this->view->reason = 'Votre mot de passe a été modifié, pour des raisons de sécurité vous avez été déconnecté(e) afin de terminer les sessions ouvertes.';
            }
        }
        Zend_Session::regenerateId();
    }

    /**
     * Guard for the user lookup endpoints (names, usernames and e-mail addresses):
     * the caller must be allowed to manage papers in the current journal.
     * Answers 403 with an empty JSON body when it is not.
     *
     * @return bool true when the request has been denied (the action must stop)
     */
    private function denyUserLookup(): bool
    {
        if (Episciences_Auth::isLogged() && Episciences_Auth::isAllowedToManagePaper()) {
            return false;
        }

        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);
        $this->getResponse()
            ->setHttpResponseCode(403)
            ->setHeader('Content-Type', 'application/json', true);
        $this->getResponse()->setBody('[]');

        return true;
    }

    public function findcasusersAction()
    {
        if ($this->denyUserLookup()) {
            return;
        }

        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);

        // Input validation and sanitization
        $keyword = isset($_GET['term']) && is_string($_GET['term']) ? trim($_GET['term']) : '';
        $ignore_list = isset($_GET['ignore_list']) && is_array($_GET['ignore_list'])
            ? array_filter(array_map(PositiveId::from(...), $_GET['ignore_list']))
            : [];

        // Early exit for invalid input
        if (empty($keyword) || strlen($keyword) < 2) {
            $this->getResponse()->setHeader('Content-Type', 'application/json');
            echo json_encode([]);
            return;
        }

        $keyword = htmlspecialchars($keyword, ENT_QUOTES | ENT_HTML401, 'UTF-8');

        try {
            $users = new Ccsd_User_Models_DbTable_User();
            $searchResults = $users->search($keyword, 100, true);

            // Convert ignore lists to hash maps for O(1) lookup instead of O(n)
            $ignoreUidMap = array_flip($ignore_list);
            $ignoreEmailMap = defined('EPISCIENCES_IGNORED_EMAILS_WHEN_INVITING_REVIEWER')
                    ? array_flip(EPISCIENCES_IGNORED_EMAILS_WHEN_INVITING_REVIEWER)
                    : [];

            // Pre-allocate result array for better memory usage
            $res = [];
            $count = 0;
            $maxResults = 100; // Reasonable limit for autocomplete
            $defaultLanguage = Episciences_Review::getDefaultLanguage();

            foreach ($searchResults as $user) {
                // Fast hash lookup instead of in_array
                if (isset($ignoreUidMap[$user['UID']]) || isset($ignoreEmailMap[$user['EMAIL']])) {
                    continue;
                }

                $this->addLocaleIfExists($user);

                // Build fullname efficiently
                $firstName = $user['FIRSTNAME'] ?? '';
                $lastName = $user['LASTNAME'] ?? '';
                $fullname = trim($firstName . ' ' . $lastName);

                // Only build label if we have a valid user
                if (!empty($fullname) && !empty($user['EMAIL'])) {
                    $res[] = [
                            'id' => (int)$user['UID'],
                            'email' => $user['EMAIL'],
                            'user_name' => $user['USERNAME'] ?? '',
                            'full_name' => $fullname,
                            'label' => $fullname . ' (' . $user['UID'] . ') - ' . $user['EMAIL'],
                            'locale' => $user['locale'] ?? $defaultLanguage
                    ];

                    // Limit results to prevent memory issues
                    if (++$count >= $maxResults) {
                        break;
                    }
                }
            }

        } catch (Exception $e) {
            // Log error but don't expose to client
            error_log('User search error: ' . $e->getMessage());
            $res = [];
        }

        // Prepare JSON response
        $jsonResponse = json_encode($res, JSON_UNESCAPED_UNICODE);

        $this->getResponse()->setHeader('Content-Type', 'application/json');
        echo $jsonResponse;
    }

    public function listAction()
    {
        if (!Episciences_Auth::isSecretary() && !Episciences_Auth::isEditor()) {
            AccessLog::denied(AccessLog::ACL_DENIED, 'role_check');
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'error', 'action' => 'deny']));
            return;
        }

        $usersList = Episciences_UsersManager::getAllUsers();

        if ($this->_helper->getHelper('FlashMessenger')->getMessages()) {
            $this->view->flashMessages = $this->_helper->getHelper('FlashMessenger')->getMessages();
        }

        $this->view->autocomplete = $this->autocomplete();
        $this->view->localUsers = $usersList['episciences'];
    }

    private function autocomplete()
    {
        $this->view->jQuery()->addJavascriptFile("/js/vendor/jquery.ui.autocomplete.html.js");
        $this->view->jQuery()->addJavascriptFile('/js/autocomplete-utils.js');
        $this->view->jQuery()->addJavascriptFile('/js/user/functions.js');
        $this->view->jQuery()->addStylesheet(VENDOR_JQUERY_UI_THEME_CSS);

        $form = new Ccsd_Form;
        $form->setAction($this->userUrl('create'))
            ->setAttrib('id', 'fuser')
            ->setAttrib('class', 'form-horizontal');

        $form->addElement('text', 'autocompletedUserSelection', [
            'label' => 'Ajouter un utilisateur',
            'placeholder' => Zend_Registry::get('Zend_Translate')->translate('Rechercher un utilisateur'),
            'class' => 'form-control'
        ]);

        // Champ caché pour stocker l'id de l'user sélectionné
        $hiddenId = new Zend_Form_Element_Hidden('selectedUserId', ['decorators' => ['decorators' => 'ViewHelper']]);
        $hiddenId->setValue(0);
        $form->addElement($hiddenId);
        Episciences_Csrf_Helper::addSessionTokenElement($form);

        $form->addElement('submit', 'select_user', [
            'label' => "Ajouter",
            'class' => 'btn btn-default',
            'disabled' => true,
            'decorators' => [['HtmlTag', ['tag' => 'div', 'openOnly' => true, 'class' => 'form-actions text-center']], 'ViewHelper']]);

        $form->addElement('button', 'create_user', [
            'label' => 'Créer un nouveau compte',
            'class' => 'btn btn-default',
            'onclick' => "subForm()",
            'decorators' => ['ViewHelper', ['HtmlTag', ['tag' => 'div', 'closeOnly' => true]]]]);


        $form->addDisplayGroup(['autocompletedUserSelection', 'select_user', 'or', 'create_user'], 'myDisplayGroup');

        return $form;
    }

    /**
     * create an episciences user account (if needed, also create a CAS account)
     * if logged in user is an admin, the new account is automatically validated, and no mail is sent
     * if user is logged in, but not an admin, he can't create a new account
     * if user is not logged in, this is a classic account creation (account is not validated, and a mail is sent)
     * @throws Zend_Db_Statement_Exception
     * @throws Exception
     */
    public function createAction(): void
    {
        if (Episciences_Auth::isSecretary() || Episciences_Auth::isEditor()) {
            $isAllowedToAddUserAccounts = true;
        } else {
            $isAllowedToAddUserAccounts = false;
        }

        if (!$isAllowedToAddUserAccounts && Episciences_Auth::isLogged()) {
            // already signed in, and not an admin: not allowed to create another account
            $error = Zend_Registry::get('Zend_Translate')->translate("Vous ne pouvez pas créer de compte, car vous en possédez déjà un");
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($error);
            return;
        }


        $displayCaptcha = CAPTCHA_BRAND === 'ALTCHA' && !$isAllowedToAddUserAccounts;

        $form = new Episciences_User_Form_Create();
        $form->setAction($this->userUrl('create'));
        $form->setActions(true)->createSubmitButton('submit', [
            'label' => 'Créer un compte',
            'class' => 'btn btn-primary'
        ]);

        if ($displayCaptcha) {
            $this->addAltchaWidgetToForm($form);
        }

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $selectedUserId = $request->getPost('selectedUserId');

        // create an episciences account from a CAS account; no selection ('0' or empty) opens the full form
        if ($request->isPost() && $selectedUserId !== null && $selectedUserId !== '' && $selectedUserId !== '0') {
            $this->addDirectoryAccount($request, $isAllowedToAddUserAccounts);
            return;
        }

        // create an account (CAS + Episciences)
        if ($request->getPost('submit') && $form->isValid($request->getPost())) {

            $formValues = $form->getValues();
            $formValues['AFFILIATIONS'] = $this->processAffiliations($formValues['AFFILIATIONS'] ?? []);

            $user = new Episciences_User($formValues);
            $user->setTime_registered();
            $user->setRegistrationDate(); // Episciences registration
            $user->setScreenName();

            // Revalidate against the value actually stored: the form validator alone
            // cannot see a conflict created between its check and this write.
            if (EmailPolicy::findConflictingUid($user->getEmail(), 0) !== null) {
                $emailElement = $form->getElement('EMAIL');
                if ($emailElement instanceof Zend_Form_Element) {
                    $emailElement->addError(
                        str_replace(
                            '%value%',
                            $user->getEmail(),
                            $this->view->translate(EmailAvailability::DEFAULT_MESSAGE)
                        )
                    );
                    AccountFieldsAccessibility::flagErrors($form);
                }
                $this->view->form = $form;
                $this->render('create');
                return;
            }

            if ($isAllowedToAddUserAccounts) {
                // admin: new account does not need to be activated, no mail is sent
                $user->setValid(1);

                $lastInsertId = $user->save();
                try {
                    $user->setUid($lastInsertId);
                } catch (Exception $e) {
                    trigger_error('Error setUid UID: ' . $lastInsertId);
                }


            } else {
                // regular user: new account is not valid, a mail is sent with an activation link

                if ($displayCaptcha && !$this->verifyAltchaToken($request->getPost('altcha', ''))) {
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage(
                        $this->view->translate('Veuillez cocher la case de vérification anti-robot avant de soumettre le formulaire.')
                    );
                    $this->view->form = $form;
                    $this->render('create');
                    return;
                }


                $user->setValid(0);
                $user->setIs_valid(); // Episciences validation

                $lastInsertId = $user->save();

                try {
                    $user->setUid($lastInsertId);
                } catch (Exception $e) {
                    trigger_error('Error setUid UID: ' . $lastInsertId);
                }

                // activation token
                try {
                    $this->sendActivationEmail($user);
                } catch (Zend_Db_Exception $e) {
                    $error = "La création du compte a échoué. Merci de réessayer.";
                    trigger_error($error . ' ' . $e->getMessage());
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($error);
                    $this->view->form = $form;
                    $this->render('create');
                    return;
                }

            }

            $this->view->userEmail = $user->getEmail();
            $this->view->fullUserName = $user->getScreenName();
            $this->view->resultMessage = Ccsd_User_Models_User::ACCOUNT_CREATE_SUCCESS;

            if ($isAllowedToAddUserAccounts) {
                $this->redirectToUser('list');
            } else {
                $this->render('create');
            }

            return;
        }

        // Si on arrive ici par autocompletion, on pré-remplit les champs *************
        $input = $request->getPost('autocompletedUserSelection');
        if ($input) {

            $userDefaults = [];
            $validator = new Zend_Validate_EmailAddress();

            if ($validator->isValid($input)) {
                $userDefaults = ['EMAIL' => $input];
            } else {
                $terms = explode(' ', $input, 2);
                if (count($terms) == 2) {
                    $userDefaults = ['FIRSTNAME' => $terms[0], 'LASTNAME' => $terms[1]];
                } elseif (count($terms) == 1) {
                    $userDefaults = ['LASTNAME' => $terms[0]];
                }
            }

            $form->setDefaults($userDefaults);
        }

        $this->view->form = $form;

    }

    /**
     * edit user account
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public function editAction(): void
    {

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        // The edited account is only ever taken from the "userid" parameter, never from the form fields
        $userUid = (int)$request->getParam('userid');
        $actingUid = Episciences_Auth::isLogged() ? (int)Episciences_Auth::getUid() : null;
        $isImpersonating = Episciences_Auth::isImpersonating();
        $isRoot = Episciences_Auth::isRoot();

        if (!AccountMutationPolicy::canEditProfile($userUid, $actingUid, $isImpersonating, $isRoot)) {
            $error = $isImpersonating
                ? "Vous ne pouvez pas modifier le compte d'un utilisateur lorsque vous utilisez la fonctionnalité de changement d'identité."
                : "Vous n'êtes pas autorisé à modifier le compte d'un autre utilisateur.";
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage(
                Zend_Registry::get('Zend_Translate')->translate($error)
            );
            $this->redirectToUser('dashboard');
            return;
        }

        $currentUid = (int)$actingUid;
        $userId = self::resolveEditedUserId($request, $isRoot, $currentUid);
        $editUrlParams = self::editUrlParams($userId, $currentUid);

        $user = new Episciences_User();
        $accountData = $this->loadProfileAccountForEdit($userId, $user);

        if ($accountData === null) {
            $this->_helper->FlashMessenger->setNamespace('danger')->addMessage('No user');
            $this->redirectToUser('list');
            return;
        }

        $oldEmail = $accountData['email'];
        $localUserDefaults = $accountData['local'];
        $userDefaults = array_merge($accountData['cas'], $localUserDefaults);
        $form = $this->createProfileEditForm($userId);
        $form->setAction($this->url(['controller' => 'user', 'action' => 'edit'] + $editUrlParams));
        $form->setActions(true)->createSubmitButton('submit', [
            'label' => 'Enregistrer les modifications',
            'class' => 'btn btn-primary'
        ]);

        $userDefaults['AFFILIATIONS'] = $this->processAffiliations($userDefaults['AFFILIATIONS'] ?? [], 'assemble');

        $form->setDefaults($userDefaults);

        // update required
        if ($request->isPost()) {

            $post = $request->getPost();

            if (!array_key_exists('submit', $post)) { // Profile editing form does not display correctly when changing language
                $this->_helper->redirector('edit', 'user', null, [PREFIX_ROUTE => RVCODE] + $editUrlParams);
                return;
            }

            if ($form->isValid(self::withStoredEmail($post, (string)$oldEmail))) {

                $values = $form->getValues();
                $values['ccsd']['USERNAME'] = $userDefaults['USERNAME'];  //otherwise the username is removed from the identity: in modification it is not used in save() method.
                if ($values['episciences']['BIOGRAPHY'] !== '') {
                    $values['episciences']['BIOGRAPHY'] = strip_tags($values['episciences']['BIOGRAPHY']);
                }
                try {
                    $values['episciences']['ADDITIONAL_PROFILE_INFORMATION'] = json_encode([
                        Episciences_User::STR_AFFILIATIONS => $this->processAffiliations($values['episciences']['AFFILIATIONS'] ?? []),
                        Episciences_User::STR_SOCIAL_MEDIAS => $values['episciences']['SOCIAL_MEDIAS'],
                        Episciences_User::STR_WEB_SITES => $values['episciences']['WEB_SITES'],
                        Episciences_User::STR_BIOGRAPHY => $values['episciences']['BIOGRAPHY']
                    ], JSON_THROW_ON_ERROR);

                } catch (JsonException $e) {
                    trigger_error($e->getMessage());
                }


                $updatedUserValues = self::bindProfileValuesToAccount($localUserDefaults, $values, $userId);

                // Initialized in Episciences_User::setAdditionalProfileInformation
                unset($updatedUserValues['AFFILIATIONS'], $updatedUserValues['SOCIAL_MEDIAS'], $updatedUserValues['WEB_SITES'], $updatedUserValues['BIOGRAPHY']);

                $user = new Episciences_User($updatedUserValues);

                $subform = $form->getSubForm('ccsd');

                if ($subform->PHOTO !== null && $subform->PHOTO->isUploaded()) {

                    $photoFileName = $subform->PHOTO->getFileName();

                    try {
                        $user->savePhoto($photoFileName);
                        $user->savePhotoWithUuid($photoFileName);

                        if ($user->getUid() === Episciences_Auth::getUid()) {
                            Episciences_Auth::incrementPhotoVersion();
                        }

                    } catch (Exception $e) {
                        $this->_helper->FlashMessenger->setNamespace('danger')->addMessage($e->getMessage());
                    }
                }

                $user->setEmail($oldEmail);

                if (!$this->saveEditedProfile($user)) {
                    $this->view->resultMessage = Ccsd_User_Models_User::ACCOUNT_EDIT_FAILURE;
                    $this->view->form = $form;
                    $this->render('edit');
                    return;
                }

                // Si on modifie son propre compte, on met à jour le cookie de la locale
                if (Episciences_Auth::getUid() === $user->getUid()) {
                    $this->refreshOwnProfileSession($user);
                }

                $this->_helper->FlashMessenger->setNamespace('success')->addMessage('Les modifications sont sauvegardées.');

                // a profile completed on the way to another page (e.g. a review invitation) goes back to it
                $returnUri = $localUserDefaults === [] && Episciences_Auth::getUid() === $user->getUid()
                    ? ProfileCompletionReturn::take()
                    : null;

                if ($returnUri !== null) {
                    $this->_helper->redirector->gotoUrl($returnUri, ['prependBase' => false]);
                } elseif ($isRoot && Episciences_Auth::getUid() !== $user->getUid()) {
                    $this->redirectToUser('list');
                } else {
                    $this->redirectToUser('dashboard');
                }

            }
        }

        $this->view->form = $form;
    }


    /**
     * Loads the CAS and local profile data for editAction(), or null when the CAS account does not exist.
     *
     * @return ?array{cas: array<string, mixed>, local: array<string, mixed>, email: ?string}
     * @throws Zend_Db_Statement_Exception
     */
    protected function loadProfileAccountForEdit(int $userId, Episciences_User $user): ?array
    {
        $ccsdUserMapper = new Ccsd_User_Models_UserMapper();
        $casUserDefaults = $ccsdUserMapper->find($userId, $user);

        if (!$casUserDefaults) {
            return null;
        }

        return [
            'cas' => $casUserDefaults->toArray(),
            'local' => $user->find($userId),
            'email' => $user->getEmail(),
        ];
    }

    protected function createProfileEditForm(int $userId): Episciences_User_Form_Edit
    {
        return new Episciences_User_Form_Edit(['UID' => $userId]);
    }

    protected function saveEditedProfile(Episciences_User $user): bool
    {
        return (bool)$user->save();
    }

    protected function refreshOwnProfileSession(Episciences_User $user): void
    {
        $user->find(Episciences_Auth::getUid()); // Modification de l'affiliations: mettre à jour les infos.
        Episciences_Auth::setIdentity($user);
        $this->setLocaleCookie(Episciences_Auth::getLangueid());
    }

    /**
     * Values saved by the profile form, always bound to the account being edited: the UID
     * posted with the form is ignored.
     *
     * @param array<string, mixed> $localUserDefaults
     * @param array{ccsd: array<string, mixed>, episciences: array<string, mixed>} $values
     * @return array<string, mixed>
     */
    private static function bindProfileValuesToAccount(array $localUserDefaults, array $values, int $uid): array
    {
        $updatedUserValues = array_merge($localUserDefaults, $values['ccsd'], $values['episciences']);
        $updatedUserValues['UID'] = $uid;

        return $updatedUserValues;
    }

    /**
     * The email is display-only in the profile form (changed on a dedicated page) and is not posted:
     * put the stored address back so that the form redisplayed after a validation error still shows it.
     * The profile subform renders flat field names (not ccsd[...]), so do not add a "ccsd" key when
     * none was posted — Zend_Form::isValid() would otherwise pass only $post['ccsd'] to the subform
     * and drop every other flat field (FIRSTNAME, LASTNAME, UID, ...).
     * Any posted value (flat or under ccsd) is overwritten, never trusted.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private static function withStoredEmail(array $post, string $storedEmail): array
    {
        $post['EMAIL'] = $storedEmail;

        if (is_array($post['ccsd'] ?? null)) {
            $post['ccsd']['EMAIL'] = $storedEmail;
        } elseif (array_key_exists('ccsd', $post)) {
            unset($post['ccsd']);
        }

        return $post;
    }

    /**
     * Account edited by editAction(): the "userid" request parameter (on display and on submission)
     * when the current user may edit other accounts, their own account otherwise.
     */
    private static function resolveEditedUserId(Zend_Controller_Request_Abstract $request, bool $canEditOtherAccounts, int $currentUid): int
    {
        $requestedUid = (int)$request->getParam('userid');
        return ($requestedUid > 0 && $canEditOtherAccounts) ? $requestedUid : $currentUid;
    }

    /**
     * URL parameters keeping the edited account in the edition form action and redirections.
     * @return array<string, int>
     */
    private static function editUrlParams(int $editedUid, int $currentUid): array
    {
        return $editedUid !== $currentUid ? ['userid' => $editedUid] : [];
    }

    /**
     * delete an episciences user account
     * (do not remove user from CAS)
     */
    public function deleteAction()
    {
        $this->_helper->viewRenderer->setNoRender();
        $this->_helper->getHelper('layout')->disableLayout();

        $request = $this->getRequest();

        // This action only handles POST submissions from a secretary.
        if (!$request->isPost() || !Episciences_Auth::isSecretary()) {
            $this->getResponse()->setHttpResponseCode(403);
            echo 0;
            return;
        }

        // The identifier must be a plain positive integer
        $userId = filter_var($request->getPost('userId'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($userId === false) {
            $this->getResponse()->setHttpResponseCode(400);
            echo 0;
            return;
        }

        // A secretary cannot delete their own account
        if ($userId === (int)Episciences_Auth::getUid()) {
            $this->getResponse()->setHttpResponseCode(403);
            echo 0;
            return;
        }

        // Each delete control carries its own per-user request token.
        $tokenName = 'user_delete_' . $userId;
        if (!Episciences_Csrf_Helper::validateToken($tokenName, (string)$request->getPost($tokenName, ''))) {
            $this->getResponse()->setHttpResponseCode(403);
            echo 0;
            return;
        }

        // Only the local account is deleted: the CAS account is shared by all journals
        if ($request->getPost('table') !== 'localUsers') {
            echo 0;
            return;
        }

        if (!$this->isJournalAccount($userId)) {
            echo 0;
            return;
        }

        if (!$this->isManageableAccount($userId)) {
            echo 0;
            return;
        }

        echo Episciences_User::deleteLocalData($userId);
    }

    /**
     * Issues a new ALTCHA proof-of-work challenge for the registration form.
     */
    public function altchaChallengeAction(): void
    {
        $challenge = ChallengeHelper::createChallenge();
        $this->getResponse()
            ->setHeader('Content-Type', 'application/json')
            ->setHeader('Cache-Control', 'no-store')
            ->setBody($challenge->toJson());
        $this->_helper->viewRenderer->setNoRender(true);
        $this->_helper->layout()->disableLayout();
    }

    /**
     * URL of an action of this controller, built by the router so that it follows the route of the site
     * (on the journal manager, the review code prefix)
     * @param array<string, int|string> $params
     */
    private function userUrl(string $action, array $params = []): string
    {
        return $this->view->url(['controller' => 'user', 'action' => $action] + $params, 'default', true);
    }

    /**
     * Redirects to an action of this controller (see userUrl())
     * @param array<string, int|string> $params route parameters
     * @param array<string, int|string> $query query string parameters
     */
    private function redirectToUser(string $action, array $params = [], array $query = []): void
    {
        $url = $this->userUrl($action, $params);
        $this->redirect($query === [] ? $url : $url . '?' . http_build_query($query));
    }

    /**
     * Adds an account of the CAS directory to the journal: user managers only, with the request token
     * of the user list page.
     */
    private function addDirectoryAccount(Zend_Controller_Request_Http $request, bool $isAllowedToAddUserAccounts): void
    {
        if (!$isAllowedToAddUserAccounts) {
            AccessLog::denied(AccessLog::ACL_DENIED, 'user_management_role_required');
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'error', 'action' => 'deny']));
            return;
        }

        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->addErrorFlash($this->view->translate(Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE));
            $this->redirectToUser('list');
            return;
        }

        $uid = PositiveId::from($request->getPost('selectedUserId'));
        $user = new Episciences_User();
        /** @var Zend_Db_Table_Row_Abstract|object|null $directoryAccount null for an unknown account */
        $directoryAccount = $uid === null ? null : (new Ccsd_User_Models_UserMapper())->find($uid, $user);

        if ($uid === null || $directoryAccount === null) {
            $this->addErrorFlash($this->view->translate("Ce compte n'existe pas."));
            $this->redirectToUser('list');
            return;
        }

        if ($user->hasLocalData($uid) && $user->hasRoles($uid)) {
            $this->addErrorFlash($this->view->translate("Cet utilisateur possède déjà un compte Episciences"));
            $this->redirectToUser('list');
            return;
        }

        $user->setScreenName();
        $user->setIs_valid();
        $user->setRegistrationDate();
        $user->setModificationDate();
        $screenName = $this->view->escape($user->getScreenName());

        if ($user->save()) {
            $success = $this->view->translate("L'utilisateur <strong>%%RECIPIENT_SCREEN_NAME%%</strong> a bien été ajouté à Episciences");
            $this->_helper->FlashMessenger->setNamespace('success')->addMessage(str_replace('%%RECIPIENT_SCREEN_NAME%%', $screenName, $success));
        } else {
            $this->addErrorFlash("L'utilisateur <strong>$screenName</strong> n'a pu être ajouté à Episciences");
        }

        $this->redirectToUser('list');
    }

    private function addErrorFlash(string $message): void
    {
        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
    }

    private function addAltchaWidgetToForm(Zend_Form $form): void
    {
        $form->addElement('hidden', AccountFormAssets::ALTCHA_ELEMENT, [
            'required' => false,
            'ignore' => true,
            'autoInsertNotEmptyValidator' => false,
            'decorators' => [
                new Episciences_Form_Decorator_CustomHtmlTag([
                    'tag' => 'altcha-widget',
                    'challenge' => $this->userUrl('altcha-challenge'),
                    'language' => Zend_Registry::get('lang'),
                ]),
                [['altchaCol' => 'HtmlTag'], ['tag' => 'div', 'class' => 'col-md-offset-3 col-md-9']],
                [['altchaRow' => 'HtmlTag'], ['tag' => 'div', 'class' => 'form-group clearfix']],
            ],
        ]);
    }

    private function verifyAltchaToken(string $raw): bool
    {
        if ($raw === '') {
            return false;
        }
        $decoded = json_decode(base64_decode($raw, true) ?: '', true);
        if (!is_array($decoded)
            || !isset($decoded['challenge']['parameters'], $decoded['solution'])
            || !is_array($decoded['challenge']['parameters'])
            || !is_array($decoded['solution'])
        ) {
            return false;
        }
        $nonce = $decoded['challenge']['parameters']['nonce'] ?? '';
        if ($nonce === '') {
            return false;
        }
        $cache = ChallengeHelper::getCache();
        if (ChallengeHelper::isReplay($nonce, $cache)) {
            return false;
        }
        $challenge = new \AltchaOrg\Altcha\Challenge(
            \AltchaOrg\Altcha\ChallengeParameters::fromArray($decoded['challenge']['parameters']),
            $decoded['challenge']['signature'] ?? null,
        );
        $solution = new \AltchaOrg\Altcha\Solution(
            counter: (int) $decoded['solution']['counter'],
            derivedKey: (string) $decoded['solution']['derivedKey'],
        );
        $result = ChallengeHelper::createAltcha()->verifySolution(
            new \AltchaOrg\Altcha\VerifySolutionOptions(
                payload: new \AltchaOrg\Altcha\Payload($challenge, $solution),
                algorithm: new \AltchaOrg\Altcha\Algorithm\Argon2id(),
            )
        );
        if (!$result->verified) {
            return false;
        }
        ChallengeHelper::markUsed($nonce, $cache);
        return true;
    }

    /**
     * user account activation
     * (when activation link has been clicked)
     */
    public function activateAction(): void
    {
        $this->sendTokenPageHeaders();

        if (!$this->activateAccountWithToken($this->getRequest()->getParam('token'))) {
            $this->view->message = "Erreur lors de l'activation du compte";
            $this->view->description = "Ce lien d'activation n'existe pas, a déjà été utilisé ou a expiré. Pour en recevoir un nouveau, utilisez la procédure « Mot de passe oublié »";
            $this->renderScript(self::ERROR_ERROR_PHTML);
            return;
        }

        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_SUCCESS)
            ->addMessage($this->view->translate(self::ACCOUNT_ACTIVATED_MESSAGE));
        $this->redirect($this->url(['controller' => 'index']));
    }

    /**
     * lost user password
     * Sends a password reset link to the e-mail address of the account, or a new activation link when the account
     * has not been activated yet. The page shows the same message whether or not an account matches.
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     * @throws Zend_Session_Exception
     */
    public function lostpasswordAction()
    {
        if (Episciences_Auth::isLogged()) {
            $this->redirectToUser('dashboard');
        }
        $form = new Ccsd_User_Form_Accountlostpassword();

        $form->setAction($this->view->url());
        $form->setActions(true)->createSubmitButton('submit', [
            'label' => 'Demander un nouveau mot de passe',
            'class' => 'btn btn-primary'
        ]);

        $displayCaptcha = CAPTCHA_BRAND === 'ALTCHA';
        if ($displayCaptcha) {
            $this->addAltchaWidgetToForm($form);
        }

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            if ($displayCaptcha && !$this->verifyAltchaToken($this->getRequest()->getPost('altcha', ''))) {
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage('Merci de compléter le <a target="_blank" rel="noopener" href="https://fr.wikipedia.org/wiki/CAPTCHA">CAPTCHA</a>');
                $this->view->form = $form;
                $this->render('lostpassword');
                return;
            }

            $this->processLostPasswordRequest((string)$form->getValue('USERNAME'));
            $this->render('lostpassword');
            return;
        }

        $this->view->form = $form;
    }

    /**
     * @return void
     * @throws Zend_Form_Exception
     */

    public function changeaccountemailAction(): void
    {


        if (!Episciences_Auth::isLogged()) {
            $this->redirectToUser('login', [], ['forward-controller' => 'user', 'forward-action' => $this->getRequest()->getActionName()]);
            return;
        }

        /** @var Zend_Controller_Request_Http $request */

        $request = $this->getRequest();

        $targetUid = $this->resolveEmailChangeTargetUid($request);

        if ($targetUid === 0) {
            $error = Episciences_Auth::isImpersonating()
                ? "Vous ne pouvez pas modifier l'adresse de courriel d'un utilisateur lorsque vous utilisez la fonctionnalité de changement d'identité."
                : "Vous n'êtes pas autorisé à modifier l'adresse de courriel d'un autre utilisateur.";
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage(
                Zend_Registry::get('Zend_Translate')->translate($error)
            );
            $this->redirectToUser('dashboard');
            return;
        }

        $target = new Episciences_User();
        try {
            $target->findWithCAS($targetUid);
        } catch (Zend_Db_Statement_Exception $e) {
            trigger_error($e->getMessage(), E_USER_ERROR);
        }

        if (!$target->getUid()) {
            return;
        }

        $form = new Ccsd_User_Form_AccountEditEmail(['excludeUid' => $targetUid, 'currentEmail' => (string)$target->getEmail()]);

        // the account owner confirms the new address from a link; a root changing another account does not
        $confirmationRequired = $targetUid === (int)Episciences_Auth::getUid();

        $form->setAction($this->view->url());
        $form->setActions(true)->createSubmitButton('submit', [
            'label' => $confirmationRequired ? 'Envoyer le lien de confirmation' : "Changer l'adresse de courriel",
            'class' => 'btn btn-primary'
        ]);

        // the field takes the new address: the current one is shown above it
        $form->setDefault('USER_UID', $target->getUid());
        $this->view->confirmationRequired = $confirmationRequired;
        $this->view->currentEmail = (string)$target->getEmail();
        // parameters of the profile edition page, whose URL is built by the view
        $this->view->cancelParams = $confirmationRequired ? [] : ['userid' => $targetUid];

        $this->processChangeEmail($request, $form, $target);

        $this->view->form = $form;
    }

    /**
     * Resolves which account this request is allowed to change the email of.
     *
     * Only the legitimate account owner (logged in, not impersonating) may
     * change their own email. Targeting any other account returns 0.
     */
    private function resolveEmailChangeTargetUid(Zend_Controller_Request_Http $request): int
    {
        $actingUid = (int)Episciences_Auth::getUid();
        $requested = (int)($request->isPost()
            ? $request->getPost('USER_UID')
            : $request->getParam('userid'));
        $target = ($requested === 0) ? $actingUid : $requested;

        if (!AccountMutationPolicy::canChangeEmail($target, $actingUid, Episciences_Auth::isImpersonating(), Episciences_Auth::isRoot())) {
            return 0;
        }

        return $target;
    }

    /**
     * lost user login
     * send the user an e-mail with a list of his logins
     * @throws Exception
     */
    public function lostloginAction(): void
    {
        if (Episciences_Auth::isLogged()) {
            $this->redirectToUser('dashboard');
            return;
        }

        $form = new Ccsd_User_Form_Accountlostlogin();
        $form->setActions(true)->createSubmitButton('submit', [
            'label' => 'Recevoir mon login',
            'class' => 'btn btn-primary'
        ]);

        $displayCaptcha = CAPTCHA_BRAND === 'ALTCHA';
        if ($displayCaptcha) {
            $this->addAltchaWidgetToForm($form);
        }

        $request = $this->getRequest();

        if ($this->getRequest()->isPost() && $form->isValid($request->getPost())) {
            if ($displayCaptcha && !$this->verifyAltchaToken($request->getPost('altcha', ''))) {
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage('Merci de compléter le <a target="_blank" rel="noopener" href="https://fr.wikipedia.org/wiki/CAPTCHA">CAPTCHA</a>');
                $this->view->form = $form;
                $this->render('lostlogin');
                return;
            }

            $this->processLostLoginRequest((string)$form->getValue('EMAIL'));

            $this->render('lostlogin');
            return;
        }

        $this->view->form = $form;
    }

    /**
     * reset user password
     * (link sent by "lost password", or to set the first password of an account created on someone's behalf)
     * @throws Exception
     */
    public function resetpasswordAction(): void
    {
        $this->sendTokenPageHeaders();

        $request = $this->getRequest();
        // On submission the token comes back in the form
        $token = $request->isPost() ? $request->getPost('token') : $request->getParam('token');

        $accountToken = $this->findPasswordToken($token, $accountStatus);

        if ($accountToken === null || $accountStatus === null) {
            $this->view->resultMessage = Ccsd_User_Models_User::ACCOUNT_RESET_PASSWORD_FAILURE;
            $this->render('resetpassword');
            return;
        }

        // the page reads as an activation when the password chosen activates the account (see resetPasswordWithToken())
        $activatesAccount = $this->activatesAccount($accountToken, $accountStatus);
        $this->view->activatesAccount = $activatesAccount;

        $form = new Ccsd_User_Form_Accountresetpassword();
        $form->setActions(true)->createSubmitButton('submit', [
            'label' => $activatesAccount ? 'Activer mon compte' : 'Changer le mot de passe',
            'class' => 'btn btn-primary'
        ]);
        if ($activatesAccount) {
            $form->getElement('PASSWORD')?->setLabel('Mot de passe');
        }
        $form->setDefault('token', $token);
        $username = $this->findUsername($accountToken->uid);
        if ($username !== null) {
            $form->setAccount($username, $accountToken->email);
        }
        $this->view->username = $username;

        if ($request->isPost() && $form->isValid($request->getPost())) {

            // The token may have been used by a concurrent request in the meantime
            $this->view->resultMessage = $this->resetPasswordWithToken($form->getValue('token'), (string)$form->getValue('PASSWORD'))
                ? Ccsd_User_Models_User::ACCOUNT_RESET_PASSWORD_SUCCESS
                : Ccsd_User_Models_User::ACCOUNT_RESET_PASSWORD_FAILURE;
            $this->render('resetpassword');
            return;
        }

        $this->view->form = $form;
    }

    /**
     * Whether the password chosen with this link also activates the account: a setup link of an account not
     * activated yet
     * @param int $accountStatus account status (VALID column) checked by findPasswordToken()
     */
    protected function activatesAccount(AccountToken $accountToken, int $accountStatus): bool
    {
        return $accountToken->purpose === TokenPurpose::ACCOUNT_SETUP && $accountStatus === 0;
    }

    /**
     * Whether an account status (VALID column) accepts this password link:
     * a password reset link requires an active account (VALID = 1);
     * a setup link applies to an account awaiting activation (VALID = 0) or already active (VALID = 1).
     */
    private static function isAccountStatusAllowedForPasswordToken(AccountToken $accountToken, ?int $status): bool
    {
        if ($status === 1) {
            return true;
        }

        return $accountToken->purpose === TokenPurpose::ACCOUNT_SETUP && $status === 0;
    }

    /**
     * The password token of a password reset page, null (and logged) when the link is refused
     * @param mixed $token the token taken from the request
     * @param int|null $accountStatus set to the account status (VALID column) checked, so that it is read only once
     * @throws Zend_Db_Exception
     */
    protected function findPasswordToken(mixed $token, ?int &$accountStatus = null): ?AccountToken
    {
        $accountStatus = null;

        $accountToken = $this->getAccountTokenRepository()->find($token, ...self::PASSWORD_TOKEN_PURPOSES);

        if ($accountToken === null) {
            self::logRefusedAccountLink($token, 'password_reset_link');
            return null;
        }

        if (!$this->isSentToCurrentAddress($accountToken)) {
            self::logLinkNotSentToCurrentAddress($accountToken);
            return null;
        }

        $status = $this->getUserMapper()->findValidStatus($accountToken->uid);

        if (!self::isAccountStatusAllowedForPasswordToken($accountToken, $status)) {
            self::logLinkOfRefusedAccountStatus($accountToken);
            return null;
        }

        $accountStatus = $status;

        return $accountToken;
    }

    /**
     * Activates the account of an activation token, which can be used only once
     * @param mixed $token the token taken from the request
     */
    protected function activateAccountWithToken(mixed $token): bool
    {
        $accountToken = $this->getAccountTokenRepository()->find($token, TokenPurpose::ACCOUNT_ACTIVATION);

        if ($accountToken === null) {
            self::logRefusedAccountLink($token, 'account_activation_link');
            return false;
        }

        // The token is revoked only once the account is active, so that the link still works after a database
        // failure. Activating twice is not possible: the second attempt fails since the account is already active.
        try {
            if (!$this->isSentToCurrentAddress($accountToken)) {
                self::logLinkNotSentToCurrentAddress($accountToken);
                return false;
            }

            $status = $this->getUserMapper()->findValidStatus($accountToken->uid);

            if ($status !== 0) {
                $this->refuseActivationOfAccountStatus($accountToken, $status);
                return false;
            }

            $this->getUserMapper()->activateAccountByUid($accountToken->uid);
        } catch (Zend_Db_Exception $e) { // e.g. the account has been activated by a concurrent request
            trigger_error($e->getMessage(), E_USER_WARNING);
            $this->revokeActivationLinksOfActiveAccount($accountToken->uid);
            return false;
        }

        $this->revokeLinksOfUpdatedAccount($accountToken->uid, TokenPurpose::ACCOUNT_ACTIVATION);

        return true;
    }

    /**
     * Refuses an activation link whose account is not awaiting activation: the link is revoked, since it can never
     * be used. An account already active is the expected outcome of a second click; any other status is logged.
     * @throws Zend_Db_Exception
     */
    private function refuseActivationOfAccountStatus(AccountToken $accountToken, ?int $status): void
    {
        if ($status !== 1) {
            self::logLinkOfRefusedAccountStatus($accountToken);
        }

        $this->getAccountTokenRepository()->revokeAll($accountToken->uid, TokenPurpose::ACCOUNT_ACTIVATION);
    }

    /**
     * After a failed activation, revokes the activation links if the account is active anyway (e.g. the FTP quota
     * step failed after the VALID update): such a link must not be able to activate the account again later
     */
    private function revokeActivationLinksOfActiveAccount(int $uid): void
    {
        try {
            if ($this->getUserMapper()->isActive($uid)) {
                $this->getAccountTokenRepository()->revokeAll($uid, TokenPurpose::ACCOUNT_ACTIVATION);
            }
        } catch (Zend_Db_Exception $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
        }
    }

    /**
     * Sets the password of the account of a password token, which can be used only once
     * @param mixed $token the token taken from the request
     */
    protected function resetPasswordWithToken(mixed $token, string $password): bool
    {
        $tokenRepository = $this->getAccountTokenRepository();
        $accountToken = $tokenRepository->consume($token, ...self::PASSWORD_TOKEN_PURPOSES);

        if ($accountToken === null || !is_string($token)) {
            return false;
        }

        try {
            if (!$this->isSentToCurrentAddress($accountToken)) {
                return false;
            }

            // read before the password is written: activatesAccount() needs the status the link was used on
            $accountStatus = $this->getUserMapper()->findValidStatus($accountToken->uid);

            if ($accountStatus === null || !self::isAccountStatusAllowedForPasswordToken($accountToken, $accountStatus)) {
                return false;
            }

            $saved = $this->writePassword($accountToken->uid, $password);
        } catch (Zend_Db_Exception $e) {
            // The password could not be written (e.g. CAS database unavailable): the link must keep working
            trigger_error($e->getMessage(), E_USER_WARNING);
            $tokenRepository->restore($token, $accountToken);
            return false;
        }

        if (!$saved) {
            return false;
        }

        if ($accountToken->purpose !== TokenPurpose::ACCOUNT_SETUP) {
            $this->revokeLinksOfUpdatedAccount($accountToken->uid, ...self::REVOKED_ON_PASSWORD_CHANGE);
            $this->notifyPasswordChanged($accountToken->uid);
            return true;
        }

        // On an account already active, the setup link changes its password: the owner is told, as with a reset link
        $changesPassword = !$this->activatesAccount($accountToken, $accountStatus);

        // A setup link proves the address: the password chosen with it also activates an account not activated yet
        // (e.g. from a review invitation, whoever created the account). The password is written first, so that a
        // password set by someone else never works on the activated account.
        if (!$this->activateAccountOfChosenPassword($accountToken->uid)) {
            $tokenRepository->restore($token, $accountToken);
            return false;
        }

        $this->revokeLinksOfUpdatedAccount($accountToken->uid, TokenPurpose::ACCOUNT_ACTIVATION, ...self::REVOKED_ON_PASSWORD_CHANGE);

        if ($changesPassword) {
            $this->notifyPasswordChanged($accountToken->uid);
        }

        return true;
    }

    /**
     * @return bool false when the account could not be activated: the setup link must keep working
     */
    private function activateAccountOfChosenPassword(int $uid): bool
    {
        try {
            $status = $this->getUserMapper()->findValidStatus($uid);

            if ($status === 1) {
                return true;
            }

            if ($status !== 0) {
                return false;
            }

            $this->getUserMapper()->activateAccountByUid($uid);
        } catch (Exception $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
            return false;
        }

        return true;
    }

    /**
     * Sets the password of an account and revokes its password links, which are now useless, and a pending e-mail change
     * @return bool false when no account was updated
     * @throws Zend_Db_Exception
     */
    protected function saveNewPassword(int $uid, string $password): bool
    {
        if (!$this->writePassword($uid, $password)) {
            return false;
        }

        $this->revokeLinksOfUpdatedAccount($uid, ...self::REVOKED_ON_PASSWORD_CHANGE);
        $this->notifyPasswordChanged($uid);

        return true;
    }

    /**
     * Login of an account, null when it cannot be read
     */
    protected function findUsername(int $uid): ?string
    {
        try {
            return $this->getUserMapper()->findUsername($uid);
        } catch (Zend_Db_Exception $e) {
            AppRegistry::getMonoLogger()?->warning(sprintf('Username of account %d could not be read: %s', $uid, $e->getMessage()));
            return null;
        }
    }

    /**
     * Tells the account owner, at the address of the account, that its password has been changed. The password is
     * changed anyway: a failure is only logged.
     */
    protected function notifyPasswordChanged(int $uid): void
    {
        try {
            Episciences_User::forgetStaticCache($uid);
            $account = new Episciences_User();
            $account->findWithCAS($uid);

            // findWithCAS() returns null for an unknown account (despite its PHPDoc): check what was loaded instead
            $notified = (int)$account->getUid() === $uid && (string)$account->getEmail() !== ''
                && (new PasswordChangeMailer(
                    $this->supportEmail(),
                    self::buildBaseUrl() . $this->view->url(['controller' => 'user', 'action' => 'lostpassword'], null, true)
                ))
                    ->notifyChanged($account, SuLogger::requestContext($this->getRequest())['ipAddress']);
        } catch (Exception $e) {
            AppRegistry::getMonoLogger()?->warning(sprintf('Password change of account %d: %s', $uid, $e->getMessage()));
            $notified = false;
        }

        if (!$notified) {
            AppRegistry::getMonoLogger()?->warning(sprintf('Password change of account %d: the account address could not be notified', $uid));
        }
    }

    /**
     * Writes the password of an account in the CAS database
     * @return bool false when no account was updated
     * @throws Zend_Db_Exception
     */
    private function writePassword(int $uid, string $password): bool
    {
        $user = new Ccsd_User_Models_User();
        $user->setUid($uid);
        $user->setPassword($password);
        $user->setTime_modified();

        return (int)$this->getUserMapper()->savePassword($user) === 1;
    }

    /**
     * Unknown, expired and already used links cannot be told apart: a link clicked twice or found in an old e-mail
     * is common, hence a Notice. A link without any token is a broken link, not logged.
     */
    private static function logRefusedAccountLink(mixed $token, string $reason): void
    {
        if (is_string($token) && $token !== '') {
            AccessLog::denied(AccessLog::TOKEN_INVALID, $reason, [], Level::Notice);
        }
    }

    /**
     * A valid link whose account has changed its address (someone may still read the former mailbox) or no longer exists
     */
    private static function logLinkNotSentToCurrentAddress(AccountToken $accountToken): void
    {
        AccessLog::denied(AccessLog::TOKEN_INVALID, 'not_current_address', [
            'account_uid' => $accountToken->uid,
            'purpose' => $accountToken->purpose->value,
        ]);
    }

    /**
     * A valid link whose account status (VALID column) does not accept it (e.g. a disabled account)
     */
    private static function logLinkOfRefusedAccountStatus(AccountToken $accountToken): void
    {
        AccessLog::denied(AccessLog::TOKEN_INVALID, 'account_status', [
            'account_uid' => $accountToken->uid,
            'purpose' => $accountToken->purpose->value,
        ]);
    }

    /**
     * Whether a link was sent to the current e-mail address of its account. The address can be changed outside of
     * this application (the CAS table is shared), so revoking the links when it changes here is not enough: a link
     * sent to a former address must not work anymore.
     * @throws Zend_Db_Exception
     */
    protected function isSentToCurrentAddress(AccountToken $accountToken): bool
    {
        $currentEmail = $this->getUserMapper()->findEmail($accountToken->uid);

        return $currentEmail !== null && strcasecmp(trim($currentEmail), trim($accountToken->email)) === 0;
    }

    /**
     * Revokes all the account links of an account, e.g. when its e-mail address changes: links sent to the former
     * address must not work anymore
     */
    protected function revokeAccountLinks(int $uid): void
    {
        $this->revokeLinksOfUpdatedAccount($uid, ...TokenPurpose::cases());
    }

    /**
     * Revokes account links once the account has been updated. A failure is only logged: the update is done and
     * must be reported as such, the links then expire on their own.
     */
    private function revokeLinksOfUpdatedAccount(int $uid, TokenPurpose ...$purposes): void
    {
        try {
            $this->getAccountTokenRepository()->revokeAll($uid, ...$purposes);
        } catch (Zend_Db_Exception $e) {
            trigger_error(sprintf('Account links of account %d could not be revoked: %s', $uid, $e->getMessage()), E_USER_WARNING);
        }
    }

    /**
     * Sends a password reset link, or a new activation link to an Episciences account not activated yet.
     * The result message is the same whether or not an account matches the username, even when the e-mail fails.
     */
    protected function processLostPasswordRequest(string $username): void
    {
        $this->view->resultMessage = Ccsd_User_Models_User::ACCOUNT_VALID_USERNAME;

        $account = $this->getUserMapper()->findByUsernameIncludingInactive($username);

        if ($account === null) {
            return;
        }

        $status = (int)$account['VALID'];

        if ($status !== 1 && $status !== 0) {
            return;
        }

        $isActive = $status === 1;

        // The CAS table is shared with other applications: only the inactive accounts created in Episciences get
        // a new activation link
        if (!$isActive && !$this->isEpisciencesAccount((int)$account['UID'])) {
            return;
        }

        try {
            $user = $this->loadUser($account);

            if ($isActive) {
                $this->sendPasswordResetEmail($user);
            } else {
                $this->sendActivationEmail($user);
            }
        } catch (Exception $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
        }
    }

    /**
     * Whether an account has its data in the application database
     */
    protected function isEpisciencesAccount(int $uid): bool
    {
        return (new Episciences_User())->hasLocalData($uid);
    }

    /**
     * Sends the usernames linked to an e-mail address.
     * The result message is the same whether or not accounts match the address, even when the e-mail fails.
     */
    protected function processLostLoginRequest(string $email): void
    {
        $this->view->resultMessage = Ccsd_User_Models_User::ACCOUNT_LOST_LOGIN_FOUND;

        $userLogins = $this->getUserMapper()->findLoginByEmail($email);

        if ($userLogins === null || $userLogins->count() === 0) {
            return;
        }

        try {
            $this->sendLostLoginEmail(new Episciences_User(['EMAIL' => $email]), $userLogins->toArray());
        } catch (Exception $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
        }
    }

    /**
     * Episciences user of a CAS account
     * @param array<string, mixed> $account
     */
    protected function loadUser(array $account): Episciences_User
    {
        $user = new Episciences_User($account);
        $user->find($user->getUid()); // Loads the Episciences data of the account

        return $user;
    }

    protected function getUserMapper(): Ccsd_User_Models_UserMapper
    {
        return new Ccsd_User_Models_UserMapper();
    }

    /**
     * Account link tokens (activation, password reset, account setup)
     */
    protected function getAccountTokenRepository(): AccountTokenRepository
    {
        return $this->accountTokenRepository ??= new AccountTokenRepository();
    }

    /**
     * Sends a new account activation link
     * @throws Zend_Db_Exception when the token cannot be saved
     */
    protected function sendActivationEmail(Episciences_User $user): void
    {
        (new AccountActivationMailer(
            $this->getAccountTokenRepository(),
            fn(array $params): string => $this->view->url($params, null, true)
        ))->send($user);
    }

    /**
     * Sends a password reset link
     * @throws Zend_Exception
     */
    protected function sendPasswordResetEmail(Episciences_User $user): void
    {
        $token = $this->getAccountTokenRepository()->issue((int)$user->getUid(), (string)$user->getEmail(), TokenPurpose::PASSWORD_RESET);

        $locale = $user->getLangueid(true);
        $template = new Episciences_Mail_Template();
        $template->findByKey(Episciences_Mail_TemplatesManager::TYPE_USER_LOST_PASSWORD);
        $template->loadTranslations();
        $template->setLocale($locale);

        $url = self::buildBaseUrl() . $this->view->url([
                'controller' => 'user',
                'action' => 'resetpassword',
                'lang' => $locale,
                'token' => $token
            ], null, true);

        $mail = new Episciences_Mail('UTF-8');
        $mail->addTag(Episciences_Mail_Tags::TAG_TOKEN_VALIDATION_LINK, $url);
        $mail->setFromReview();
        $mail->setTo($user);
        $mail->setSubject($template->getSubject());
        $mail->setTemplate($template->getPath(), $template->getKey() . '.phtml');
        $mail->writeMail();
    }

    /**
     * Sends the usernames linked to an e-mail address, mentioning the accounts not activated yet
     * @param array<int, array<string, mixed>> $userLogins
     * @throws Zend_Exception
     */
    protected function sendLostLoginEmail(Episciences_User $user, array $userLogins): void
    {
        $listeUserLogins = '';

        try {
            $unValidatedAccount = Zend_Registry::get('Zend_Translate')->translate(" (Vous n'avez pas encore validé ce compte par le courriel de validation)");
        } catch (Exception $e) {
            $unValidatedAccount = " (Vous n'avez pas encore validé ce compte par le courriel de validation)";
        }
        foreach ($userLogins as $login) {
            $listeUserLogins .= '- ' . $login['USERNAME'];
            if ($login['VALID'] == 0) {
                $listeUserLogins .= $unValidatedAccount;
            }
            $listeUserLogins .= "\n";
        }

        $template = new Episciences_Mail_Template();
        $template->findByKey(Episciences_Mail_TemplatesManager::TYPE_USER_LOST_LOGIN);
        $template->loadTranslations();
        $template->setLocale(Episciences_Tools::getLocale());

        $mail = new Episciences_Mail('UTF-8');
        $mail->addTag(Episciences_Mail_Tags::TAG_MAIL_ACCOUNT_USERNAME_LIST, $listeUserLogins);
        $mail->setFromReview();
        $mail->setTo($user);
        $mail->setSubject($template->getSubject());
        $mail->setTemplate($template->getPath(), $template->getKey() . '.phtml');
        $mail->writeMail();
    }

    /**
     * The token is in the URL of the page: it must not leak through the Referer header nor be cached
     */
    private function sendTokenPageHeaders(): void
    {
        $this->getResponse()
            ->setHeader('Referrer-Policy', 'no-referrer', true)
            ->setHeader('Cache-Control', 'no-store', true);
    }

    /**
     * Change User password
     * @throws Exception
     */
    public function changepasswordAction(): void
    {
        if (Episciences_Auth::isImpersonating()) {
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)
                ->addMessage($this->view->translate('Modification de compte interdite sous switch-user.'));
            $this->redirectToUser('dashboard');
            return;
        }

        // Retour de l'activation OK
        if ($this->getRequest()->getParam('change') == 'done') {
            $this->render('changepassword');
            return;
        }

        $form = new Ccsd_User_Form_Accountchangepassword();
        $identity = Episciences_Auth::getInstance()->getIdentity();
        if ($identity instanceof Ccsd_User_Models_User) {
            $form->setAccount($identity->getUsername(), $identity->getEmail());
        }
        $form->setAction($this->view->url());
        $form->setActions(true)->createSubmitButton('submit', [
            'label' => 'Changer le mot de passe',
            'class' => 'btn btn-primary'
        ]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()
                ->getPost())) {

            $userMapper = new Ccsd_User_Models_UserMapper();

            $testPreviousPassword = $userMapper->findByUsernamePassword(Episciences_Auth::getInstance()->getIdentity()
                ->getUsername(), $form->getValue('PREVIOUS_PASSWORD'));

            // the error is shown on the field it is about (WCAG 3.3.1)
            $fieldError = match (true) {
                $testPreviousPassword === null => [NewPasswordFields::PREVIOUS_PASSWORD, "Votre ancien mot de passe n'est pas correct."],
                $form->getValue('PASSWORD') === $form->getValue('PREVIOUS_PASSWORD') => [NewPasswordFields::PASSWORD, 'Le nouveau mot de passe doit être différent du mot de passe actuel.'],
                default => null,
            };

            if ($fieldError !== null) {
                $form->getElement($fieldError[0])?->addError($this->view->translate($fieldError[1]));
                AccountFieldsAccessibility::flagErrors($form);
                $this->view->form = $form;
                $this->render('changepassword');
                return;
            }

            try {

                if ($this->saveNewPassword((int)Episciences_Auth::getUid(), (string)$form->getValue('PASSWORD'))) {
                    $this->redirectToUser('logout', ['reason' => 'passwordupdated', 'lang' => Episciences_Auth::getLangueid()]);
                } else {
                    $this->view->resultMessage = $this->view->message("Échec de la modification. Votre mot de passe n'a pas été changé.", 'danger');
                    $this->render('changepassword');
                }
            } catch (Exception $e) {
                $this->view->resultMessage = $this->view->message("Échec de la modification. Votre mot de passe n'a pas été changé.", 'danger');
                $this->render('changepassword');
            }
        }

        $this->view->form = $form;
    }

    // GESTION DES ROLES *******************************************************************************************

    /**
     * Retourne tous les logins associés à un email et les détails d'un compte utilisateurs par login
     * @throws Exception
     */
    public function ajaxfindusersbymailAction(): void
    {
        if ($this->denyUserLookup()) {
            return;
        }

        $result = '';
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        $request = $this->getRequest();
        $detailByLogin = [];
        $email = $request->getPost('email');
        if ($request && $request->isXmlHttpRequest() && is_string($email)) {
            $userMapper = new Ccsd_User_Models_UserMapper();
            /** @var Zend_Db_Table_Rowset_Abstract $rowSet */
            $rowSet = $userMapper->findLoginByEmail($email);
            if ($rowSet) {
                $rowsetArray = $rowSet->toArray();
                foreach ($rowsetArray as $array) {
                    $login = $array['USERNAME'];
                    $resRowset = $userMapper->findByUsernameOrUID($login, false);
                    if ($resRowset) {
                        $detailByLogin[$login] = $resRowset->toArray()[0];
                    }
                }
            }
        }

        try {
            $result = json_encode($detailByLogin, JSON_THROW_ON_ERROR);

        } catch (Exception $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
        }

        echo $result;

    }

    /**
     * Get users with the same lastname
     * @throws Exception
     */

    public function findusersbyfirstnameandnameAction(): void
    {
        if ($this->denyUserLookup()) {
            return;
        }

        $result = [];

        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        $request = $this->getRequest();

        if ($request) {
            $lastname = $request->getPost('lastName');


            if ($request->isXmlHttprequest() && is_string($lastname)) {
                $userMapper = new Episciences_User_UserMapper();
                /** @var Zend_Db_Table_Rowset_Abstract $rowSet */
                $rowSet = $userMapper->findUserByFirstNameAndName($lastname);
                if ($rowSet) {
                    $result = $rowSet->toArray();
                }

            }

        }

        echo json_encode($result);
    }

    public function ajaxfindcasuserAction(): void
    {
        if ($this->denyUserLookup()) {
            return;
        }

        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);
        $user = null;

        $request = $this->getRequest();

        if ($request) {
            $uid = PositiveId::from($request->getPost('uid'));

            if ($uid === null) {
                $this->getResponse()->setHttpResponseCode(404);
            } elseif ($request->isXmlHttprequest()) {
                $user = new Episciences_User();
                $user->findWithCAS($uid);

            }

        }

        echo Zend_Json::encode($user);
    }

    /**
     * user roles form
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Form_Exception
     */
    public function rolesformAction(): void
    {
        $this->_helper->layout->disableLayout();
        $this->view->jQuery()->addJavascriptFile('/js/reviewer/functions.js');

        $request = $this->getRequest();

        if ($request) {

            if (!$this->isAjaxPost()) {
                return;
            }

            $uid = PositiveId::from($request->getPost('uid'));
            if (!$this->isJournalAccount($uid) || !$this->isManageableAccount($uid)) {
                $this->_helper->viewRenderer->setNoRender();
                return;
            }

            $user = new Episciences_User();
            $user->find($uid);
            $userRoles = $user->getRoles() ?? [];

            $roles = self::grantableRoles();
            $translator = Zend_Registry::get('Zend_Translate');

            // Verify whether the user has the editor role
            $isEditor = in_array(Episciences_Acl::ROLE_EDITOR, $userRoles) ||
                in_array(Episciences_Acl::ROLE_CHIEF_EDITOR, $userRoles) ||
                in_array(Episciences_Acl::ROLE_GUEST_EDITOR, $userRoles);

            // Retrieve the current availability status
            $isAvailable = false;
            if ($isEditor) {
                $isAvailable = Episciences_UsersManager::isEditorAvailable($uid, RVID);
            }

            // Modify the editor role labels to include the availability checkbox
            $editorRoles = [
                Episciences_Acl::ROLE_EDITOR,
                Episciences_Acl::ROLE_CHIEF_EDITOR,
                Episciences_Acl::ROLE_GUEST_EDITOR
            ];

            foreach ($roles as $roleId => $roleLabel) {
                // Translate the role label (HTML: the checkboxes are not escaped)
                $translatedLabel = Episciences_Acl::getRoleLabelHtml($roleId);

                if (in_array($roleId, $editorRoles)) {
                    // Check only if the user has this specific role and is unavailable.
                    $hasThisRole = in_array($roleId, $userRoles);
                    $checked = ($hasThisRole && !$isAvailable) ? 'checked' : '';
                    $roles[$roleId] = '<div style="display: flex; justify-content: space-between; align-items: center;">' .
                        '<span>' . $translatedLabel . '</span>' .
                        '<span class="editor-availability-checkbox">' .
                        '<input type="checkbox" name="is_unavailable_' . $uid . '" value="1" ' . $checked . ' id="is_unavailable_' . $uid . '">' .
                        '<label for="is_unavailable_' . $uid . '">' . $translator->translate('unavailable') . '</label>' .
                        '</span>' .
                        '</div>';
                } else {
                    $roles[$roleId] = $translatedLabel;
                }
            }

            $form = new Zend_Form();
            $form->setAction($this->url(['controller' => 'user', 'action' => 'saveroles']));
            $element = new Zend_Form_Element_MultiCheckbox('roles_' . $uid, ['multiOptions' => $roles]);
            $element->setValue($userRoles);
            $element->setSeparator('<br/>');
            $element->removeDecorator('Label');
            $element->addDecorator('HtmlTag', ['tag' => 'div', 'class' => "checkbox"]);
            $element->setAttrib('escape', false);
            //$element->getDecorator('HtmlTag')->setOption('tag', 'div');
            $form->addElement($element);

            $button = new Zend_Form_Element_Button('updateUserRoles');
            $button->setLabel("Valider")
                ->setOptions(["class" => "btn btn-sm btn-primary"])
                ->removeDecorator('DtDdWrapper')
                ->removeDecorator('Label')
                ->setAttrib('type', 'submit');
            $form->addElement($button);

            $button = new Zend_Form_Element_Button('cancel');
            $button->setLabel("Annuler")
                ->setOptions(["class" => "btn btn-sm btn-default"])
                ->removeDecorator('DtDdWrapper')
                ->removeDecorator('HtmlTag')
                ->removeDecorator('Label')
                ->setAttrib('onclick', 'closeResult()');
            $form->addElement($button);

            $this->_helper->layout->disableLayout();
            $this->view->form = $form;
            $this->view->uid = $uid;
            $this->view->csrfToken = Episciences_Csrf_Helper::generateToken('user_saveroles_' . (int)$uid);
            $this->renderScript('user/roles_form.phtml');
        }
    }

    /**
     * save user roles
     */
    public function saverolesAction()
    {
        $this->_helper->viewRenderer->setNoRender();
        $this->_helper->layout->disableLayout();

        $request = $this->getRequest();

        // This action only handles POST submissions from an authenticated user.
        if (!$request->isPost() || !Episciences_Auth::isLogged()) {
            $this->getResponse()->setHttpResponseCode(403);
            echo 0;
            return;
        }

        $params = $request->getPost();
        $uid = PositiveId::from($params['uid'] ?? null);

        if (!$this->isJournalAccount($uid)) {
            echo 0;
            return;
        }

        // The form rendered by rolesformAction carries a per-user request token.
        $tokenName = 'user_saveroles_' . (int)$uid;
        if (!Episciences_Csrf_Helper::validateToken($tokenName, $params[$tokenName] ?? '')) {
            $this->getResponse()->setHttpResponseCode(403);
            echo 0;
            return;
        }

        if (!$this->isManageableAccount($uid)) {
            echo 0;
            return;
        }

        if (array_key_exists('roles_' . $uid, $params)) {
            $roles = $params['roles_' . $uid];
        } else {
            $roles = [];
        }

        // Restrict submitted roles to those the current user is allowed to assign.
        $editableRoles = self::grantableRoles();
        $roles = array_values(array_intersect((array)$roles, array_keys($editableRoles)));

        $user = new Episciences_User();

        // Save roles
        $rolesSaved = $user->saveUserRoles($uid, $roles);

        // Save the editor availability if the user has an editor role
        if ($rolesSaved) {
            $editorRoles = [
                Episciences_Acl::ROLE_EDITOR,
                Episciences_Acl::ROLE_CHIEF_EDITOR,
                Episciences_Acl::ROLE_GUEST_EDITOR
            ];

            // Check if the user has at least one editor role
            $hasEditorRole = !empty(array_intersect($roles, $editorRoles));

            if ($hasEditorRole) {
                // If the checkbox is unchecked -> editor AVAILABLE
                $isUnavailable = array_key_exists('is_unavailable_' . $uid, $params);
                $isAvailable = !$isUnavailable;
                Episciences_UsersManager::setEditorAvailability($uid, RVID, $isAvailable);
            }
        }


        if ($rolesSaved) {
            echo 1;
        } else {
            echo 0;
        }
    }

    /**
     * partial render: display user role tags
     * use "uid" param for searching user in database
     */
    public function displaytagsAction()
    {
        $this->_helper->layout->disableLayout();

        if (!$this->isAjaxPost()) {
            return;
        }

        $uid = PositiveId::from($this->getRequest()->getPost('uid'));
        if (!$this->isJournalAccount($uid)) {
            $this->_helper->viewRenderer->setNoRender();
            return;
        }

        $user = new Episciences_User();
        $user->find($uid);
        $userRoles = $user->getRoles() ?? [];
        if (count($userRoles) > 1) {
            foreach (array_keys($userRoles, Episciences_Acl::ROLE_MEMBER) as $key) {
                unset ($userRoles[$key]);
            }
        }
        $this->view->roles = $userRoles;
        $this->renderScript('partials/user_roles.phtml');
        $this->_helper->layout->disableLayout();
    }

    /**
     * Whether the request is a POST sent by a script; answers 403 otherwise
     */
    private function isAjaxPost(): bool
    {
        $request = $this->getRequest();
        if ($request instanceof Zend_Controller_Request_Http && $request->isPost() && $request->isXmlHttpRequest()) {
            return true;
        }

        AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'ajax_post_required');
        $this->_helper->viewRenderer->setNoRender();
        $this->getResponse()->setHttpResponseCode(403);

        return false;
    }

    /**
     * Whether $uid is an account of the current journal; answers 404 otherwise, as for an unknown account
     */
    private function isJournalAccount(?int $uid): bool
    {
        if ($uid !== null && (new Episciences_User())->hasRoles($uid, RVID)) {
            return true;
        }

        AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'user_not_in_journal', ['target_uid' => $uid]);
        $this->getResponse()->setHttpResponseCode(404);

        return false;
    }

    /**
     * Whether the current user may change the roles of the journal account $uid, or remove it; answers 403 otherwise.
     * Nobody changes their own account from these pages.
     */
    private function isManageableAccount(int $uid): bool
    {
        if ($uid === (int)Episciences_Auth::getUid()) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'own_account_roles', ['target_uid' => $uid]);
            $this->getResponse()->setHttpResponseCode(403);
            return false;
        }

        $targetRoles = (new Episciences_User())->fetchJournalRoles($uid, RVID);
        if (!AccountManagementPolicy::canManage($targetRoles, Episciences_Auth::isSecretary(), Episciences_Auth::isRoot())) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'account_management_role_required', ['target_uid' => $uid]);
            $this->getResponse()->setHttpResponseCode(403);
            return false;
        }

        return true;
    }

    /**
     * Roles the current user may grant or withdraw, keyed by role code
     *
     * Redundant with Episciences_Acl::getEditableRoles() today (an editor only gets the reviewer role,
     * secretaries and above get every editable role); kept in case the ACL opens the page to other roles.
     *
     * @return array<string, string>
     */
    private static function grantableRoles(): array
    {
        $editableRoles = (new Episciences_Acl())->getEditableRoles();
        $grantable = AccountManagementPolicy::grantableRoles(array_keys($editableRoles), Episciences_Auth::isSecretary());

        return array_intersect_key($editableRoles, array_flip($grantable));
    }

    public function ajaxdeletephotoAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $params = $request->getPost();

        if (!$request->isXmlHttpRequest() || !isset($params['uid'])) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        $actingUid = Episciences_Auth::isLogged() ? (int)Episciences_Auth::getUid() : null;
        $photoOwnerUid = (int)$params['uid'];

        if (
            !Episciences_Csrf_Helper::validateRequestToken($request) ||
            !AccountMutationPolicy::canDeletePhoto($photoOwnerUid, $actingUid, Episciences_Auth::isImpersonating(), Episciences_Auth::isRoot())
        ) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $user = new Ccsd_User_Models_User(['uid' => $photoOwnerUid]);
        $user->setUuid(Episciences_UserManager::getUuidFromUid($photoOwnerUid));
        $user->deletePhoto();

        // '1': the caller's own photo (navbar thumbnails to refresh), '2': another account's photo
        if ($photoOwnerUid === $actingUid) {
            Episciences_Auth::incrementPhotoVersion();
            $this->getResponse()->setBody('1');
        } else {
            $this->getResponse()->setBody('2');
        }
    }

    public function photoAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);
        $size = $this->getParam('size', Ccsd_User_Models_User::IMG_NAME_NORMAL);
        $backgroundColor = $this->getParam('bgcolor');
        if (!is_string($backgroundColor)) {
            $backgroundColor = null; // e.g. ?bgcolor[]=x
        }

        if ($size === Ccsd_User_Models_User::IMG_NAME_INITIALS) {
            // The initials avatar is built from the name sent in the request: it is never written to disk,
            // otherwise the first request for a user would set the avatar served to everyone for that user
            $screenName = $this->getParam('name', '');
            // The router has already decoded the URL segment: decoding it again would turn a "+" of the name into a space
            $screenName = is_string($screenName) ? html_entity_decode($screenName, ENT_QUOTES | ENT_HTML5) : '';
            $this->sendInitialsAvatar(Episciences_View_Helper_GetAvatar::asSvg($screenName, $backgroundColor));
            return;
        }

        if (!in_array($size, [Ccsd_User_Models_User::IMG_NAME_THUMB, Ccsd_User_Models_User::IMG_NAME_NORMAL, Ccsd_User_Models_User::IMG_NAME_LARGE], true)) {
            $size = Ccsd_User_Models_User::IMG_NAME_NORMAL;
        }

        $photoPathName = false;
        $imageMimeType = 'image/jpg';
        $uid = $this->photoOwnerUid();

        if ($uid > 0) {
            $user = new Ccsd_User_Models_User(['uid' => $uid]);
            $photoPathName = $user->getPhotoPathName($size);
        }

        if (!$photoPathName) {
            // Same image and same headers whatever the cause: no photo, unknown account or refused profile.
            // Revalidated at each use: the URL is the one of the real photo, which a login may unlock
            $this->sendPhoto(APPLICATION_PATH . self::DEFAULT_IMG_PATH, self::IMAGE_SVG_XML, 'private, no-cache');
            return;
        }

        $this->sendPhoto($photoPathName, $imageMimeType);
    }

    /**
     * Owner of the photo asked for: the account addressed by the "uuid" parameter when the visitor may
     * see its profile, the logged-in user without parameter, 0 otherwise.
     *
     * The former "uid" parameter is no longer resolved: a request holding it gets the default image.
     */
    private function photoOwnerUid(): int
    {
        $request = $this->getRequest();

        if ($request->getParam('uuid') !== null) {
            return ProfileAccess::current()->resolveViewableUid($request->getParam('uuid')) ?? 0;
        }

        if ($request->getParam('uid') !== null) {
            return 0;
        }

        return (int)Episciences_Auth::getUid();
    }

    private function sendPhoto(string $photoPathName, string $imageMimeType, ?string $cacheControl = null): void
    {
        $data = file_get_contents($photoPathName);
        $modifiedTime = filemtime($photoPathName);
        $size = filesize($photoPathName);
        $maxAge = $cacheControl === null ? 3600 : 0;

        $expires = gmdate('D, d M Y H:i:s \G\M\T', time() + $maxAge);

        $this->getResponse()
            ->setHeader('Last-Modified', $modifiedTime, true)
            ->setHeader('ETag', md5((string)$modifiedTime), true)
            ->setHeader('Expires', $expires, true)
            ->setHeader('Pragma', '', true)
            ->setHeader('Cache-Control', $cacheControl ?? 'private, max-age=' . $maxAge, true)
            ->setHeader('Content-Type', $imageMimeType, true)
            ->setHeader('Content-Security-Policy', self::SVG_CSP, true)
            ->setHeader('Content-Length', $size, true)
            ->setBody($data);
    }

    private function sendInitialsAvatar(string $svg): void
    {
        // The URL holds everything the image depends on (name, uid, bgcolor, photo version)
        $maxAge = 3600;

        $this->getResponse()
            ->setHeader('ETag', md5($svg), true)
            ->setHeader('Expires', gmdate('D, d M Y H:i:s \G\M\T', time() + $maxAge), true)
            ->setHeader('Pragma', '', true)
            ->setHeader('Cache-Control', 'private, max-age=' . $maxAge, true)
            ->setHeader('Content-Type', self::IMAGE_SVG_XML, true)
            ->setHeader('Content-Security-Policy', self::SVG_CSP, true)
            ->setHeader('Content-Length', strlen($svg), true)
            ->setBody($svg);
    }

    /**
     * @param Zend_Controller_Request_Http $request
     * @param Ccsd_User_Form_AccountEditEmail $form
     * @param Episciences_User $target Already-loaded, detached account whose email is being changed
     *                                  (self, or another account for a secretary).
     * @return void
     * @throws Zend_Form_Exception
     * @throws Exception
     */

    private function processChangeEmail(
        Zend_Controller_Request_Http $request,
        Ccsd_User_Form_AccountEditEmail $form,
        Episciences_User $target
    ): void
    {
        $targetUid = $target->getUid();
        $currentEmail = (string)$target->getEmail();

        $userMapper = new Ccsd_User_Models_UserMapper();

        $userLogins = $userMapper->findLoginByEmail($currentEmail);

        $isNotAllowedToChangeEmail = $userLogins !== null && count($userLogins) > 1;


        if ($isNotAllowedToChangeEmail) {


            $infoMsg = $this->view->translate('Plusieurs comptes ont été créés avec cette adresse de courriel.');

            $infoMsg .= '<blockquote>';
            $infoMsg .= $this->view->translate('Dans un premier temps, vous devriez procéder à la fusion de tous vos comptes.');
            $infoMsg .= '<br>';
            $infoMsg .= $this->view->translate('Merci de contacter');
            $infoMsg .= ' ';
            $infoMsg .= sprintf("<a href='mailto:%s'>%s", EPISCIENCES_SUPPORT, $this->view->translate('le support technique'));
            $infoMsg .= '</a>';
            $infoMsg .= ' ';
            $infoMsg .= $this->view->translate("en spécifiant le compte que vous souhaitez conserver et l'identifiant auteur IdHAL à conserver (si vous en avez plusieurs)");
            $infoMsg .= '</blockquote>';
            $infoMsg .= $this->view->translate("Voici la liste des noms d'utilisateur trouvés pour votre compte :");


            $this->view->userloginsStr = $this->foundLoginsAndIsValidatedMentionAccount($userLogins->toArray());

            $this->view->infoMsg = $infoMsg;

        }

        $this->view->isNotAllowedToChangeEmail = $isNotAllowedToChangeEmail;

        if (!$request->isPost() || !$request->get('submit')) {
            return;
        }

        $post = $request->getPost();

        // Restrict to safe internal route segments: rejects anything containing a
        // scheme/host/path separator, so this can never become an off-site redirect.
        $fController = $this->sanitizeForwardRouteSegment($request->getParam('forward-controller', 'user'), 'user');
        $fAction = $this->sanitizeForwardRouteSegment($request->getParam('forward-action', 'change_account_email'), 'change_account_email');

        $self = (int)Episciences_Auth::getUid();

        if ($isNotAllowedToChangeEmail) {
            $this->flashChangeEmailMessage(self::ERROR, Ccsd_User_Models_User::ACCOUNT_RESET_EMAIL_FAILURE);
            return;
        }

        if (!$form->isValid($post)) {
            return;
        }

        $newEmail = EmailPolicy::normalize((string)$form->getValue('EMAIL'));

        if ($newEmail === '') {
            $this->flashChangeEmailMessage(self::ERROR, Ccsd_User_Models_User::ACCOUNT_RESET_EMAIL_FAILURE);
            return;
        }

        if (EmailPolicy::findConflictingUid($newEmail, $targetUid) !== null) {
            $this->flashChangeEmailMessage(self::ERROR, Ccsd_User_Models_User::ACCOUNT_RESET_EMAIL_FAILURE);
            return;
        }

        // The account owner must confirm the new address; a root changing another account does not
        if ($targetUid === $self) {
            if ($this->requestEmailChange($target, $newEmail)) {
                $this->redirectToForward($fController, $fAction, $targetUid, $self);
            }
            return;
        }

        $target->setEmail($newEmail);

        if (!$target->save()) {
            $this->flashChangeEmailMessage(self::ERROR, Ccsd_User_Models_User::ACCOUNT_RESET_EMAIL_FAILURE);
            return;
        }

        $this->revokeAccountLinks((int)$targetUid);
        $this->getEmailChangeService()->notifyChangedByAdministrator($target, $currentEmail, $newEmail);

        $this->flashChangeEmailMessage(self::SUCCESS, Ccsd_User_Models_User::ACCOUNT_RESET_EMAIL_SUCCESS);
        $this->redirectToForward($fController, $fAction, $targetUid, $self);
    }

    /**
     * Sends the confirmation link of a new address requested by the account owner; the address is not changed yet
     * @return bool whether the link was sent
     */
    protected function requestEmailChange(Episciences_User $account, string $newEmail): bool
    {
        $client = SuLogger::requestContext($this->getRequest());

        try {
            $status = $this->getEmailChangeService()->request($account, $newEmail, $client['ipAddress']);
        } catch (Zend_Db_Exception $e) {
            AppRegistry::getMonoLogger()?->warning(sprintf('E-mail change of account %d: %s', (int)$account->getUid(), $e->getMessage()));
            $status = EmailChangeStatus::FAILED;
        }

        if ($status === EmailChangeStatus::LINK_SENT) {
            $message = sprintf(
                $this->view->translate("Un lien de confirmation a été envoyé à %s. L'adresse de votre compte ne changera qu'une fois ce lien ouvert et confirmé."),
                $newEmail
            );
            $this->_helper->FlashMessenger->setNamespace(self::SUCCESS)->addMessage($message);
            return true;
        }

        $this->flashChangeEmailMessage(self::ERROR, $status === EmailChangeStatus::TOO_SOON
            ? "Un lien de confirmation vient d'être envoyé. Merci de patienter une minute avant d'en demander un nouveau."
            : Ccsd_User_Models_User::ACCOUNT_RESET_EMAIL_FAILURE);

        return false;
    }

    /**
     * Confirmation of a new e-mail address, from the link sent to it. Opening the link shows a button: the change
     * is applied on submission only, so that a mail client or a scanner opening the link does not apply it.
     */
    public function confirmemailchangeAction(): void
    {
        $this->sendTokenPageHeaders();

        $request = $this->getRequest();
        // On submission the token comes back in the form
        $token = $request->isPost() ? $request->getPost('token') : $request->getParam('token');
        $service = $this->getEmailChangeService();
        $form = self::emailChangeLinkForm(is_string($token) ? $token : '', 'confirm-email-change', 'Confirmer la nouvelle adresse');

        if (!$request->isPost() || !$form->isValid($request->getPost())) {
            $this->view->pendingAddress = $service->pendingAddress($token);
            $this->view->validLink = $this->view->pendingAddress !== null;
            $this->view->formExpired = $request->isPost();
            $this->view->form = $form;
            return;
        }

        try {
            $confirmation = $service->confirm($token);
        } catch (Zend_Db_Exception $e) {
            AppRegistry::getMonoLogger()?->warning('E-mail change confirmation failed: ' . $e->getMessage());
            $this->view->status = EmailChangeStatus::FAILED->name;
            return;
        }

        $this->view->status = $confirmation->status->name;

        if ($confirmation->status === EmailChangeStatus::CHANGED && $confirmation->uid === (int)Episciences_Auth::getUid()) {
            $this->refreshIdentity($confirmation->uid);
        }
    }

    /**
     * Own account changed: refresh the session from a fresh read of the account
     */
    protected function refreshIdentity(int $uid): void
    {
        Episciences_Auth::updateIdentity($this->freshAccount($uid));
    }

    /**
     * Account read again from the databases, not from the request-level cache, which holds the former values
     */
    protected function freshAccount(int $uid): Episciences_User
    {
        Episciences_User::forgetStaticCache($uid);
        $fresh = new Episciences_User();
        $fresh->findWithCAS($uid);

        return $fresh;
    }

    /**
     * Cancellation of a pending e-mail change, from the link sent to the current address. As for the confirmation,
     * opening the link shows a button and the change is cancelled on submission only.
     */
    public function cancelemailchangeAction(): void
    {
        $this->sendTokenPageHeaders();

        $request = $this->getRequest();
        // On submission the token comes back in the form
        $token = $request->isPost() ? $request->getPost('token') : $request->getParam('token');
        $service = $this->getEmailChangeService();
        $form = self::emailChangeLinkForm(is_string($token) ? $token : '', 'cancel-email-change', 'Annuler le changement');

        if (!$request->isPost() || !$form->isValid($request->getPost())) {
            $this->view->validLink = $service->isValidCancelLink($token);
            $this->view->formExpired = $request->isPost();
            $this->view->form = $form;
            return;
        }

        try {
            $status = $service->cancel($token);
        } catch (Zend_Db_Exception $e) {
            AppRegistry::getMonoLogger()?->warning('E-mail change cancellation failed: ' . $e->getMessage());
            $status = EmailChangeStatus::FAILED;
        }

        $this->view->status = $status->name;
        $this->view->isLogged = Episciences_Auth::isLogged();
    }

    /**
     * Button of an e-mail change link page, with the link token and an anti-CSRF token
     */
    private static function emailChangeLinkForm(string $token, string $salt, string $label): Zend_Form
    {
        $form = new Zend_Form();
        $form->setMethod('post');
        $form->addElement('hidden', 'token', ['value' => $token, 'decorators' => ['ViewHelper']]);
        // the page may stay open a while before the button is clicked (the default is 5 minutes)
        $form->addElement('hash', 'csrf_token', ['salt' => $salt, 'timeout' => self::EMAIL_CHANGE_FORM_TIMEOUT, 'decorators' => ['ViewHelper']]);
        $form->addElement('submit', 'confirm', [
            'label' => $label,
            'class' => 'btn btn-primary',
            'decorators' => ['ViewHelper'],
        ]);
        $form->setDecorators(['FormElements', 'Form']);

        return $form;
    }

    protected function getEmailChangeService(): EmailChangeService
    {
        return new EmailChangeService(
            $this->getAccountTokenRepository(),
            new EmailChangeMailer($this->supportEmail()),
            new EmailChangeAccounts(),
            fn(string $action, string $token): string => self::buildBaseUrl() . $this->view->url([
                    'controller' => 'user',
                    'action' => $action,
                    'token' => $token,
                ], null, true)
        );
    }

    /**
     * Address given in the account notices to report a change that was not made by the account owner: the technical
     * support of the journal when set, the platform one otherwise
     */
    private function supportEmail(): string
    {
        $journal = defined('RVID') && RVID > 0 ? Episciences_ReviewsManager::find(RVID) : false;
        $journalSupport = $journal instanceof Episciences_Review
            ? $journal->getSetting(Episciences_Review::SETTING_CONTACT_TECH_SUPPORT_EMAIL)
            : null;

        return EmailChangeMailer::resolveSupportEmail($journalSupport, EPISCIENCES_SUPPORT);
    }

    /**
     * Translates $translationKey and pushes it to the flash messenger under $namespace
     * (self::SUCCESS / self::ERROR). Factors out the pattern repeated across every
     * outcome branch of processChangeEmail().
     */
    private function flashChangeEmailMessage(string $namespace, string $translationKey): void
    {
        $message = $this->view->translate($translationKey);
        $this->_helper->FlashMessenger->setNamespace($namespace)->addMessage($message);
    }

    /**
     * Redirects to the forward controller/action, appending ?userid= when the
     * target isn't the acting user's own account. Factors out the pattern
     * repeated across every success branch of processChangeEmail().
     */
    private function redirectToForward(string $fController, string $fAction, int $targetUid, int $self): void
    {
        $url = $this->url(['controller' => $fController, 'action' => $fAction]);
        if ($targetUid !== $self) {
            $url = $this->url(['controller' => $fController, 'action' => $fAction, 'userid' => $targetUid]);
            }
        $this->redirect($url);
    }

    /**
     * Restricts a 'forward-controller' / 'forward-action' request value to a safe
     * internal route segment (letters, digits, underscore, hyphen), falling back
     * to $default otherwise. Prevents it from being used to build an off-site
     * redirect URL (e.g. a scheme/host smuggled in as "forward-controller").
     */
    private function sanitizeForwardRouteSegment(mixed $value, string $default): string
    {
        return is_string($value) && preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/', $value) ? $value : $default;
    }

    /**
     * @param array $userLogins
     * @return string
     */
    private function foundLoginsAndIsValidatedMentionAccount(array $userLogins = []): string
    {

        try {
            $unValidatedAccount = Zend_Registry::get('Zend_Translate')->translate(" (Vous n'avez pas encore validé ce compte par le courriel de validation)");
        } catch (Zend_Exception $e) {
            $unValidatedAccount = " (You haven't yet validated this account with the validation e-mail)";
        }

        $count = count($userLogins);

        $loginsListStr = $count > 0 ? '<ul>' : '';

        foreach ($userLogins as $login) {


            $loginsListStr .= '<li>';
            $loginsListStr .= $login['USERNAME'];

            if ($login['VALID'] === 0) {
                $loginsListStr .= $unValidatedAccount;
            }

            $loginsListStr .= '</li>';
        }

        $loginsListStr .= $count > 0 ? '</ul>' : '';

        return $loginsListStr;

    }

    /**
     * Change User api password
     * @throws Exception
     */
    public function resetapipasswordAction(): void
    {
        if (Episciences_Auth::isImpersonating()) {
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)
                ->addMessage($this->view->translate('Modification de compte interdite sous switch-user.'));
            $this->_helper->redirector('dashboard', 'user', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        $form = new Episciences_User_Form_ApiResetPassword();
        $form->setAction($this->view->url());
        $form->setActions(true)->createSubmitButton('submit', [
            'label' => 'Réinitialiser le mot de passe API',
            'class' => 'btn btn-primary'
        ]);

        /** @var Zend_Http_ $request */

        $request = $this->getRequest();

        if ($request->isPost()) {

            $posts = $request->getPost();

            if (isset($posts['submit']) && $form->isValid($posts)) {

                /** @var Episciences_User $user */
                $user = Episciences_Auth::getUser();

                $user->setApiPassword(password_hash($posts['API_PASSWORD'], PASSWORD_DEFAULT));

                $result = $user->save(false, false);


                if ($result) {

                    $successMsg = "Votre mot de passe API a bien été réinitialisé";

                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_SUCCESS)->addMessage($successMsg);
                    $this->redirectToUser('dashboard');

                } else {
                    $this->view->resultMessage = $this->view->message(
                        "Échec de la modification. Votre mot de passe API n'a pas été changé.",
                        Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR
                    );

                }

                $this->render('change_api_password');

            }
        }

        $this->view->form = $form;
    }

    /**
     * @param Episciences_User $user
     * @return void
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */

    private function synchroniseLocalUserFromCasIfNecessary(Episciences_User $user): void
    {
        $localUserData = $user->toArray();
        unset($localUserData['ROLES'], $localUserData['affiliations'], $localUserData['web_sites'], $localUserData['biography'], $localUserData['social_medias']); // to fix PHP Notice: Array to string conversion
        $res = $user->findWithCAS($user->getUid());

        if ($res === null) {
            trigger_error("This account could not be found.", E_USER_ERROR);
        }

        $casUserData = $user->toArray();
        unset($casUserData['ROLES'], $casUserData['affiliations'], $casUserData['web_sites'], $casUserData['social_medias']);

        if (!empty(array_diff($localUserData, $casUserData))) {
            $data = array_merge($localUserData, $casUserData);
            $user = new Episciences_User($data);
            $user->save(false, false);
        }
    }

    /**
     * Process affiliations by assembling or disassembling them based on the operation type
     * @param $input
     * @param string|null $operationType
     * @return array
     */

    private function processAffiliations($input, ?string $operationType = 'disassemble'): array
    {

        if (empty($input)) {
            return [];
        }

        $input = is_array($input) ? $input : [$input];
        $output = [];

        foreach ($input as $index => $value) {
            if (empty($value)) {
                continue;
            }

            $output[$index] = match ($operationType) {
                'disassemble' => $this->disassembleAffiliation($value),
                'assemble' => $this->assembleAffiliation($value),
                default => ['label' => '', 'rorId' => ''],
            };
        }

        return $output;
    }

    private function disassembleAffiliation($value, string $separator = '#'): array
    {
        if (is_array($value) && isset($value['label'], $value['rorId'])) {
            return $value;
        }

        if (is_string($value)) {
            [$label, $rorId] = array_pad(explode($separator, $value), 2, '');
            $label = trim($label);
            $rorId = trim($rorId);

            if (!Episciences_Tools::isRorIdentifier($rorId)) {
                $rorId = '';
            }

            return ['label' => $label, 'rorId' => $rorId];
        }

        return ['label' => '', 'rorId' => ''];
    }

    private function assembleAffiliation($value, string $separator = '#'): string
    {
        if (is_array($value)) {
            $label = $value['label'] ?? '';
            $rorId = $value['rorId'] ?? '';
            return $rorId ? "{$label}{$separator}{$rorId}" : $label;
        }

        return is_string($value) ? $value : '';
    }

    private function addLocaleIfExists(array &$user): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $select = $db->select()
                ->from(T_USERS, ['LANGUEID'])
                ->where('`UID` = ?', (int)$user['UID']);

        $languageId = $db->fetchOne($select);

        if ($languageId) {
            $user['locale'] = $languageId;
        }
    }

}
