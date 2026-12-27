<?php

declare(strict_types=1);

namespace WapplerSystems\FeRegistration\Service;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Http\SetCookieBehavior;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;

/**
 * Logs a frontend user in without a login form: used right after a registration without double opt-in.
 *
 * TYPO3 has no public API for this. A login is normally the outcome of FrontendUserAuthentication::start() with
 * credentials in the request, which runs in the FrontendUserAuthenticator middleware before any plugin. This
 * service therefore takes the steps AbstractUserAuthentication::checkAuthentication() takes after a successful check,
 * in the same order:
 * - createUserSession() turns the request's session into a fixated user session, the data of the guest session is
 *   carried over (as on a form login), and the identifier is regenerated under the same condition as there,
 * - the new session and the "send cookie" behaviour are stored on the authentication object.
 * The middleware applies both to the response on the way out, also to a response propagated by a redirect
 * finisher, because the propagation middleware sits inside the authenticator.
 *
 * userSession, setCookie and regenerateSessionId() are protected, hence the reflection. If a TYPO3 update renames them, login() logs the
 * failure and returns false: the account still exists, the visitor signs in with the form.
 */
final class FrontendLoginService implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * @param array<string, mixed> $userRecord the complete fe_users row (uid, username, usergroup, …)
     */
    public function login(ServerRequestInterface $request, array $userRecord): bool
    {
        $frontendUser = $request->getAttribute('frontend.user');
        if (!$frontendUser instanceof FrontendUserAuthentication || (int)($userRecord['uid'] ?? 0) <= 0) {
            return false;
        }
        if ((int)($userRecord['disable'] ?? 0) !== 0 || (int)($userRecord['deleted'] ?? 0) !== 0) {
            return false;
        }

        try {
            $guestData = $frontendUser->getSession()->getData();
            $session = $frontendUser->createUserSession($userRecord);
            $session->overrideData($guestData);

            $reflection = new \ReflectionObject($frontendUser);
            $this->findProperty($reflection, 'userSession')->setValue($frontendUser, $session);
            $frontendUser->user = $userRecord;
            if (!$session->isNew()) {
                $this->findMethod($reflection, 'regenerateSessionId')->invoke($frontendUser);
            }
            $this->findProperty($reflection, 'setCookie')->setValue($frontendUser, SetCookieBehavior::Send);
        } catch (\Throwable $e) {
            $this->logger?->error('Automatic login after registration failed', [
                'uid' => (int)$userRecord['uid'],
                'exception' => $e->getMessage(),
            ]);
            return false;
        }

        return true;
    }

    private function findMethod(\ReflectionObject $reflection, string $name): \ReflectionMethod
    {
        $class = $reflection;
        while ($class !== false) {
            if ($class->hasMethod($name)) {
                return $class->getMethod($name);
            }
            $class = $class->getParentClass();
        }
        throw new \RuntimeException(sprintf('Method "%s" not found on the frontend user authentication', $name), 1798400003);
    }

    private function findProperty(\ReflectionObject $reflection, string $name): \ReflectionProperty
    {
        $class = $reflection;
        while ($class !== false) {
            if ($class->hasProperty($name)) {
                return $class->getProperty($name);
            }
            $class = $class->getParentClass();
        }
        throw new \RuntimeException(sprintf('Property "%s" not found on the frontend user authentication', $name), 1798400001);
    }
}
