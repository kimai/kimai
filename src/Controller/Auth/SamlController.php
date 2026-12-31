<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Controller\Auth;

use App\Configuration\SamlConfigurationInterface;
use App\Entity\User;
use App\Saml\SamlAuthFactory;
use App\Saml\SamlLogoutSubscriber;
use App\Saml\SamlRequestStorage;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

#[Route(path: '/saml')]
final class SamlController extends AbstractController
{
    use TargetPathTrait;

    public function __construct(
        private readonly SamlAuthFactory $authFactory,
        private readonly SamlConfigurationInterface $samlConfiguration,
        private readonly Security $security,
        private readonly SamlRequestStorage $requestStorage,
        private readonly LoggerInterface $logger,
    )
    {
    }

    #[Route(path: '/login', name: 'saml_login')]
    public function loginAction(Request $request): Response
    {
        if (!$this->samlConfiguration->isActivated()) {
            throw $this->createNotFoundException('SAML deactivated');
        }

        $session = $request->getSession();
        $authErrorKey = SecurityRequestAttributes::AUTHENTICATION_ERROR;

        $error = null;

        if ($request->attributes->has($authErrorKey)) {
            $error = $request->attributes->get($authErrorKey);
        } elseif ($session->has($authErrorKey)) {
            $error = $session->get($authErrorKey);
            $session->remove($authErrorKey);
        }

        if ($error !== null) {
            if (\is_object($error) && method_exists($error, 'getMessage')) {
                $error = $error->getMessage();
            }
            throw new \RuntimeException($error);
        }

        $firewallName = $this->security->getFirewallConfig($request)?->getName();
        if ($firewallName === null || $firewallName === '') {
            throw new ServiceUnavailableHttpException(message: 'Unknown firewall.');
        }

        // this can be an absolute URL including query parameters
        $redirectTarget = $this->getTargetPath($session, $firewallName);
        if ($redirectTarget === null || $redirectTarget === '') {
            $redirectTarget = $this->generateUrl('homepage', [], UrlGeneratorInterface::ABSOLUTE_URL);
        }

        // the protocol defines max 80 byte for RelayState, even if most IdP support more - see #5752
        if (method_exists($this->samlConfiguration, 'cleanupLongRelayState') && $this->samlConfiguration->cleanupLongRelayState()) {
            if (\strlen($redirectTarget) > 80 && ($pos = stripos($redirectTarget, '?')) !== false) {
                $redirectTarget = substr($redirectTarget, 0, $pos);
            }
        }

        $auth = $this->authFactory->create();
        $url = $auth->login($redirectTarget, [], false, false, true);
        if ($url === null) {
            throw new \RuntimeException('SAML login failed');
        }

        $response = new RedirectResponse($url);

        // remember the login, to verify that the response of the identity provider belongs to this browser
        $requestId = $auth->getLastRequestID();
        if (\is_string($requestId) && $requestId !== '') {
            $this->requestStorage->addRequestId($request, $response, $requestId);
        }

        return $response;
    }

    #[Route(path: '/metadata', name: 'saml_metadata')]
    public function metadataAction(): Response
    {
        if (!$this->samlConfiguration->isActivated()) {
            throw $this->createNotFoundException('SAML deactivated');
        }

        $metadata = $this->authFactory->create()->getSettings()->getSPMetadata();

        $response = new Response($metadata);
        $response->headers->set('Content-Type', 'application/xml');

        return $response;
    }

    #[Route(path: '/acs', name: 'saml_acs')]
    public function assertionConsumerServiceAction(): Response
    {
        if (!$this->samlConfiguration->isActivated()) {
            throw $this->createNotFoundException('SAML deactivated');
        }

        throw new \RuntimeException('You must configure the check path in your firewall.');
    }

    /**
     * The "Single Logout Service" for the identity provider, which is called with:
     * - a logout request, if the user logged out at the identity provider
     * - a logout response, as answer to the logout request that Kimai sent when the user logged out here
     */
    #[Route(path: '/logout', name: 'saml_logout')]
    public function logoutAction(Request $request): Response
    {
        if (!$this->samlConfiguration->isActivated()) {
            throw $this->createNotFoundException('SAML deactivated');
        }

        $isResponse = $request->query->has('SAMLResponse');

        if (!$isResponse && !$request->query->has('SAMLRequest')) {
            return $this->redirectToRoute('logout');
        }

        $auth = $this->authFactory->create();

        // php-saml redirects to the RelayState of the request if the identity provider has no logout URL:
        // the logout request must not be processed then, as this would be an open redirect
        if (!$isResponse && empty($auth->getSLOResponseUrl())) {
            throw new BadRequestHttpException('SAML logout is not configured');
        }

        $url = null;
        $error = null;

        try {
            // php-saml must neither delete the session nor redirect on its own, both is done by Symfony
            $url = $auth->processSLO(true, null, false, null, true);
            if (\count($auth->getErrors()) > 0) {
                $error = (string) $auth->getLastErrorReason();
            }
        } catch (\Throwable $ex) {
            // a message that cannot be decoded or parsed
            $error = $ex->getMessage();
        }

        if ($error !== null) {
            $this->logger->warning('SAML logout failed: ' . $error);

            if (!$isResponse) {
                throw new BadRequestHttpException('Invalid SAML logout request');
            }
        }

        if ($isResponse || !\is_string($url) || $url === '') {
            // the session was already terminated, before the logout request was sent to the identity provider
            return $this->redirectToRoute('homepage');
        }

        // sessions which were restored from a remember-me cookie do not use the SamlToken
        $user = $this->security->getUser();
        if ($user instanceof User && $user->isSamlUser()) {
            // the SamlLogoutSubscriber redirects to the identity provider, after Symfony terminated the session
            $request->attributes->set(SamlLogoutSubscriber::LOGOUT_URL, $url);

            return $this->security->logout(false) ?? new RedirectResponse($url);
        }

        return new RedirectResponse($url);
    }
}
