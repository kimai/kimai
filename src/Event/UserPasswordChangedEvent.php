<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Event;

/**
 * Triggered after a new password was set for an existing user and the user was successfully saved.
 *
 * Not triggered for:
 * - new users
 * - users of an external authentication (LDAP, SAML), whose local password is unusable
 * - automatic re-hashing of an unchanged password during login
 */
final class UserPasswordChangedEvent extends AbstractUserEvent
{
}
