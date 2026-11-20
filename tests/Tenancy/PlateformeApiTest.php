<?php

declare(strict_types=1);

namespace App\Tests\Tenancy;

use App\Entity\SuperAdmin;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Création, invitation du directeur, suspension et réactivation d'une école par le super-admin.
 * Prérequis : clés JWT générées et base centrale de test migrée.
 */
final class PlateformeApiTest extends WebTestCase
{
    private const SLUG = 'plateforme_a';
    private const PASSWORD = 'Motdepasse-Test-1';
    private const ADMIN_EMAIL = 'admin-plateforme@test.local';
    private const DIRECTEUR = 'directeur@plateforme-a.test';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->cleanup();
        self::assertSame(0, $this->runCommand('admin:create', ['email' => self::ADMIN_EMAIL, '--password' => self::PASSWORD]));
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    public function testAdminRoutesRequireAnAdminToken(): void
    {
        $this->client->jsonRequest('POST', '/admin/tenants', ['slug' => self::SLUG, 'name' => 'X']);

        self::assertResponseStatusCodeSame(401);
    }

    public function testCreationRejectsInvalidInput(): void
    {
        $token = $this->adminLogin();

        $this->post('/admin/tenants', ['slug' => 'Mauvais Slug', 'name' => 'X'], $token);
        self::assertResponseStatusCodeSame(422);

        $this->post('/admin/tenants', ['slug' => self::SLUG, 'name' => ' '], $token);
        self::assertResponseStatusCodeSame(422);
    }

    public function testFullLifecycle(): void
    {
        $admin = $this->adminLogin();

        // Création, puis doublon refusé
        $ecole = $this->post('/admin/tenants', ['slug' => self::SLUG, 'name' => 'École Plateforme'], $admin);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('active', $ecole['status']);
        $this->post('/admin/tenants', ['slug' => self::SLUG, 'name' => 'Autre'], $admin);
        self::assertResponseStatusCodeSame(409);

        // Invitation : un lien, un jeton exploitable
        $invitation = $this->post('/admin/tenants/'.self::SLUG.'/invitation', ['email' => self::DIRECTEUR, 'nom' => 'Directeur'], $admin);
        self::assertResponseStatusCodeSame(201);
        $jeton = $this->jeton($invitation['lien']);

        // Avant la définition du mot de passe, aucune connexion possible
        $this->login(self::PASSWORD);
        self::assertResponseStatusCodeSame(401);

        // Nouvelle invitation : l'ancien lien est invalidé
        $invitation2 = $this->post('/admin/tenants/'.self::SLUG.'/invitation', ['email' => self::DIRECTEUR], $admin);
        self::assertResponseStatusCodeSame(201);
        $this->definirMotDePasse($jeton, self::PASSWORD);
        self::assertResponseStatusCodeSame(400);

        // Mot de passe trop court, puis succès, puis jeton à usage unique
        $jeton2 = $this->jeton($invitation2['lien']);
        $this->definirMotDePasse($jeton2, 'court');
        self::assertResponseStatusCodeSame(422);
        $this->definirMotDePasse($jeton2, self::PASSWORD);
        self::assertResponseStatusCodeSame(204);
        $this->definirMotDePasse($jeton2, self::PASSWORD.'x');
        self::assertResponseStatusCodeSame(400);

        // Le compte actif ne peut plus être réinvité
        $this->post('/admin/tenants/'.self::SLUG.'/invitation', ['email' => self::DIRECTEUR], $admin);
        self::assertResponseStatusCodeSame(409);

        // Connexion du directeur
        $this->login(self::PASSWORD);
        self::assertResponseIsSuccessful();
        $directeur = json_decode((string) $this->client->getResponse()->getContent(), true)['token'];

        // Suspension : connexion impossible et jeton en cours refusé
        $this->post('/admin/tenants/'.self::SLUG.'/suspendre', [], $admin);
        self::assertResponseIsSuccessful();
        $this->login(self::PASSWORD);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/api/me', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$directeur]);
        self::assertResponseStatusCodeSame(401);

        // Réactivation : tout fonctionne à nouveau ; une école active ne se réactive pas
        $this->post('/admin/tenants/'.self::SLUG.'/reactiver', [], $admin);
        self::assertResponseIsSuccessful();
        $this->post('/admin/tenants/'.self::SLUG.'/reactiver', [], $admin);
        self::assertResponseStatusCodeSame(409);
        $this->client->request('GET', '/api/me', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$directeur]);
        self::assertResponseIsSuccessful();
    }

    private function adminLogin(): string
    {
        $this->client->jsonRequest('POST', '/admin/login', ['email' => self::ADMIN_EMAIL, 'password' => self::PASSWORD]);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true)['token'];
    }

    private function login(string $password): void
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => self::DIRECTEUR, 'password' => $password], ['HTTP_X_TENANT' => self::SLUG]);
    }

    private function definirMotDePasse(string $jeton, string $password): void
    {
        $this->client->jsonRequest('POST', '/api/mot-de-passe/definir', ['token' => $jeton, 'password' => $password], ['HTTP_X_TENANT' => self::SLUG]);
    }

    private function jeton(string $lien): string
    {
        parse_str((string) parse_url($lien, \PHP_URL_QUERY), $query);
        self::assertSame(self::SLUG, $query['ecole'] ?? null);

        return (string) $query['token'];
    }

    /** @param array<string, mixed> $body */
    private function post(string $uri, array $body, string $token): array
    {
        $this->client->jsonRequest('POST', $uri, $body, ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function cleanup(): void
    {
        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);

        $em = static::getContainer()->get('doctrine')->getManager('default');
        $admin = $em->getRepository(SuperAdmin::class)->findOneBy(['email' => self::ADMIN_EMAIL]);
        if (null !== $admin) {
            $em->remove($admin);
            $em->flush();
        }
    }

    private function runCommand(string $name, array $input): int
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);

        return (new CommandTester($application->find($name)))->execute($input);
    }
}
