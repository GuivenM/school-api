<?php

declare(strict_types=1);

namespace App\Tests\Tenancy;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Contrôles d'accès de l'espace famille (léger : pas de jeu de notes). Prérequis : clés JWT et base centrale de test. */
final class EspaceFamilleApiTest extends WebTestCase
{
    private const SLUG = 'famille_a';
    private const PASSWORD = 'Motdepasse-Test-1';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        self::assertSame(0, $this->runCommand('tenant:create', ['slug' => self::SLUG, 'name' => 'École famille']));
        foreach (['directeur', 'tuteur'] as $role) {
            self::assertSame(0, $this->runCommand('tenant:user:create', [
                'slug' => self::SLUG, 'email' => $role.'@famille-a.test', 'role' => $role, '--password' => self::PASSWORD,
            ]));
        }
    }

    protected function tearDown(): void
    {
        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        parent::tearDown();
    }

    public function testPersonnelIsRefusedOnFamilyRoutes(): void
    {
        $this->get('/api/me/eleves', $this->login('directeur'));

        self::assertResponseStatusCodeSame(403);
    }

    public function testTutorWithoutChildrenSeesNothing(): void
    {
        $token = $this->login('tuteur');

        self::assertSame([], $this->get('/api/me/eleves', $token));
        self::assertResponseIsSuccessful();

        $this->get('/api/me/inscriptions/1/bulletin', $token);
        self::assertResponseStatusCodeSame(404);
        $this->get('/api/me/inscriptions/1/notes', $token);
        self::assertResponseStatusCodeSame(404);
    }

    private function login(string $role): string
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => $role.'@famille-a.test', 'password' => self::PASSWORD], ['HTTP_X_TENANT' => self::SLUG]);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true)['token'];
    }

    private function get(string $uri, string $token): mixed
    {
        $this->client->request('GET', $uri, [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function runCommand(string $name, array $input): int
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);

        return (new CommandTester($application->find($name)))->execute($input);
    }
}
