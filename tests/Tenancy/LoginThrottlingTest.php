<?php

declare(strict_types=1);

namespace App\Tests\Tenancy;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Blocage après trop d'échecs. La limite est abaissée à 3 pour ce test seulement (.env.test la désactive ailleurs). */
final class LoginThrottlingTest extends WebTestCase
{
    private const SLUG = 'limite_a';
    private const EMAIL = 'directeur@limite-a.test';
    private const PASSWORD = 'Motdepasse-Test-1';

    private KernelBrowser $client;
    private ?string $ancienneLimite = null;
    private ?string $ancienneLimiteIp = null;

    protected function setUp(): void
    {
        $this->ancienneLimite = $_SERVER['LOGIN_MAX_ATTEMPTS'] ?? null;
        $this->ancienneLimiteIp = $_SERVER['LOGIN_MAX_ATTEMPTS_IP'] ?? null;
        $this->definirLimite('LOGIN_MAX_ATTEMPTS', '3');
        $this->definirLimite('LOGIN_MAX_ATTEMPTS_IP', '15');

        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->runCommand('cache:pool:clear', ['pools' => ['cache.rate_limiter']]);
        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        self::assertSame(0, $this->runCommand('tenant:create', ['slug' => self::SLUG, 'name' => 'École limite']));
        self::assertSame(0, $this->runCommand('tenant:user:create', [
            'slug' => self::SLUG, 'email' => self::EMAIL, 'role' => 'directeur', '--password' => self::PASSWORD,
        ]));
    }

    protected function tearDown(): void
    {
        $this->runCommand('cache:pool:clear', ['pools' => ['cache.rate_limiter']]);
        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        $this->definirLimite('LOGIN_MAX_ATTEMPTS', $this->ancienneLimite);
        $this->definirLimite('LOGIN_MAX_ATTEMPTS_IP', $this->ancienneLimiteIp);
        parent::tearDown();
    }

    public function testBlockedAfterTooManyFailures(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->login('mauvais-mot-de-passe');
            self::assertResponseStatusCodeSame(401);
        }

        // Bloqué : même le bon mot de passe est refusé
        $this->login(self::PASSWORD);
        self::assertResponseStatusCodeSame(401);

        // La limite levée, le même mot de passe fonctionne : c'était bien le blocage
        $this->runCommand('cache:pool:clear', ['pools' => ['cache.rate_limiter']]);
        $this->login(self::PASSWORD);
        self::assertResponseIsSuccessful();
    }

    private function login(string $password): void
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => self::EMAIL, 'password' => $password], ['HTTP_X_TENANT' => self::SLUG]);
    }

    private function definirLimite(string $nom, ?string $valeur): void
    {
        if (null === $valeur) {
            unset($_SERVER[$nom], $_ENV[$nom]);
            putenv($nom);

            return;
        }
        $_SERVER[$nom] = $_ENV[$nom] = $valeur;
        putenv($nom.'='.$valeur);
    }

    private function runCommand(string $name, array $input): int
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);

        return (new CommandTester($application->find($name)))->execute($input);
    }
}
