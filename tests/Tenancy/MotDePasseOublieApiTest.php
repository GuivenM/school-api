<?php

declare(strict_types=1);

namespace App\Tests\Tenancy;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;

/** « Mot de passe oublié » : demande, email, définition du nouveau mot de passe. Prérequis : symfony/mailer installé. */
final class MotDePasseOublieApiTest extends WebTestCase
{
    private const SLUG = 'oubli_a';
    private const EMAIL = 'secretariat@oubli-a.test';
    private const ANCIEN = 'Ancien-mot-de-passe-1';
    private const NOUVEAU = 'Nouveau-mot-de-passe-2';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        self::assertSame(0, $this->runCommand('tenant:create', ['slug' => self::SLUG, 'name' => 'École oubli']));
        self::assertSame(0, $this->runCommand('tenant:user:create', [
            'slug' => self::SLUG, 'email' => self::EMAIL, 'role' => 'secretariat', '--password' => self::ANCIEN,
        ]));
    }

    protected function tearDown(): void
    {
        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        parent::tearDown();
    }

    public function testResetFlow(): void
    {
        $this->demande(self::EMAIL);
        self::assertResponseStatusCodeSame(202);
        self::assertEmailCount(1);

        /** @var Email $mail */
        $mail = self::getMailerMessage(0);
        self::assertSame(1, preg_match('/token=([a-f0-9]{64})/', (string) $mail->getTextBody(), $m));

        $this->definir($m[1], 'court');
        self::assertResponseStatusCodeSame(422);
        $this->definir($m[1], self::NOUVEAU);
        self::assertResponseStatusCodeSame(204);
        $this->definir($m[1], self::NOUVEAU.'x');
        self::assertResponseStatusCodeSame(400);

        $this->login(self::ANCIEN);
        self::assertResponseStatusCodeSame(401);
        $this->login(self::NOUVEAU);
        self::assertResponseIsSuccessful();
    }

    public function testUnknownAccountGetsSameAnswerAndNoEmail(): void
    {
        $this->demande('inconnu@oubli-a.test');

        self::assertResponseStatusCodeSame(202);
        self::assertEmailCount(0);
    }

    public function testInvalidEmailIsRejected(): void
    {
        $this->demande('pas-un-email');

        self::assertResponseStatusCodeSame(422);
    }

    private function demande(string $email): void
    {
        $this->client->jsonRequest('POST', '/api/mot-de-passe/demande', ['email' => $email], ['HTTP_X_TENANT' => self::SLUG]);
    }

    private function definir(string $token, string $password): void
    {
        $this->client->jsonRequest('POST', '/api/mot-de-passe/definir', ['token' => $token, 'password' => $password], ['HTTP_X_TENANT' => self::SLUG]);
    }

    private function login(string $password): void
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => self::EMAIL, 'password' => $password], ['HTTP_X_TENANT' => self::SLUG]);
    }

    private function runCommand(string $name, array $input): int
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);

        return (new CommandTester($application->find($name)))->execute($input);
    }
}
