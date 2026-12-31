<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Saml;

use App\Configuration\SamlConfigurationInterface;
use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Utils;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @final
 */
class SamlAuthFactory
{
    public function __construct(
        private readonly RequestStack $request,
        private readonly SamlConfigurationInterface $configuration,
        #[Autowire('%kernel.debug%')]
        private readonly bool $debug = false,
    ) {
    }

    public function create(): Auth
    {
        if (null !== $this->request->getMainRequest() && $this->request->getMainRequest()->isFromTrustedProxy()) {
            Utils::setProxyVars(true);
        }

        $settings = $this->configuration->getConnection();

        // in debug mode php-saml prints the reason of a rejected message into the response, which is visible
        // to unauthenticated visitors: this is only acceptable during development, Kimai logs the reason anyway
        if (!$this->debug) {
            $settings['debug'] = false;
        }

        // php-saml would reject every response to a login that was started in Kimai, because it does not know
        // the pending requests of the browser: the SamlAuthenticator applies this setting instead
        if (isset($settings['security']) && \is_array($settings['security'])) {
            unset($settings['security']['rejectUnsolicitedResponsesWithInResponseTo']);
        }

        return new Auth($settings);
    }
}
