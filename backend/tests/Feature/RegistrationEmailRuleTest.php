<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Requests\RegisterRequest;
use Tests\TestCase;

/**
 * Registration checks that an email's domain can receive mail unless the setting turns it off. Only the test suite
 * turns it off (phpunit.xml), so production and local development always run the DNS check.
 */
class RegistrationEmailRuleTest extends TestCase
{
    private const VARIABLE = 'SECURITY_VERIFY_REGISTRATION_EMAIL_DOMAIN';

    public function test_the_email_domain_is_checked_when_nothing_turns_it_off(): void
    {
        $saved = [$_ENV[self::VARIABLE] ?? null, $_SERVER[self::VARIABLE] ?? null, getenv(self::VARIABLE)];
        unset($_ENV[self::VARIABLE], $_SERVER[self::VARIABLE]);
        putenv(self::VARIABLE);

        try {
            $security = require base_path('config/security.php');
        } finally {
            [$_ENV[self::VARIABLE], $_SERVER[self::VARIABLE]] = [$saved[0], $saved[1]];
            putenv(self::VARIABLE.'='.$saved[2]);
        }
        config(['security.verify_registration_email_domain' => $security['verify_registration_email_domain']]);

        $this->assertTrue($security['verify_registration_email_domain']);
        $this->assertContains('email:rfc,dns', (new RegisterRequest)->rules()['email']);
    }

    public function test_the_check_can_be_turned_off_where_there_is_no_network(): void
    {
        config(['security.verify_registration_email_domain' => false]);

        $rules = (new RegisterRequest)->rules()['email'];

        $this->assertContains('email:rfc', $rules);
        $this->assertNotContains('email:rfc,dns', $rules);
    }
}
