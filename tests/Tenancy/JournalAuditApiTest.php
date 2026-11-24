<?php

declare(strict_types=1);

namespace App\Tests\Tenancy;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Journal d'audit : changements, mots de passe masqués, connexions, accès réservé au directeur. */
final class JournalAuditApiTest extends WebTestCase
{
    private const SLUG = 'journal_a';
    private const PASSWORD = 'Motdepasse-Test-1';

    private KernelBrowser $client;
    /** @var array<string, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        self::assertSame(0, $this->runCommand('tenant:create', ['slug' => self::SLUG, 'name' => 'École journal']));
        foreach (['directeur', 'comptable'] as $role) {
            self::assertSame(0, $this->runCommand('tenant:user:create', [
                'slug' => self::SLUG, 'email' => $role.'@jr-a.test', 'role' => $role, '--password' => self::PASSWORD,
            ]));
        }
        $this->tokens['directeur'] = $this->login('directeur@jr-a.test');
        $this->tokens['comptable'] = $this->login('comptable@jr-a.test');
    }

    protected function tearDown(): void
    {
        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        parent::tearDown();
    }

    public function testCreationEtModificationSontJournalisees(): void
    {
        $niveau = $this->call('POST', '/api/niveaux', 'directeur', ['code' => '6E', 'libelle' => 'Sixième', 'ordre' => 1]);
        self::assertResponseStatusCodeSame(201);
        $this->call('PATCH', $niveau['@id'], 'directeur', ['libelle' => 'Sixieme'], 'application/merge-patch+json');
        self::assertResponseIsSuccessful();

        $creations = $this->journal('entite=Niveau&evenement=creation');
        self::assertCount(1, $creations);
        self::assertSame('directeur@jr-a.test', $creations[0]['acteurEmail']);
        self::assertSame('POST /api/niveaux', $creations[0]['requete']);
        self::assertSame('Sixième', $creations[0]['changements']['libelle']['apres']);

        $modifications = $this->journal('entite=Niveau&evenement=modification');
        self::assertCount(1, $modifications);
        // MySQL réordonne les clés d'une colonne JSON : on compare clé par clé
        self::assertSame('Sixième', $modifications[0]['changements']['libelle']['avant']);
        self::assertSame('Sixieme', $modifications[0]['changements']['libelle']['apres']);
        self::assertArrayNotHasKey('code', $modifications[0]['changements'], 'seuls les champs modifiés sont listés');
    }

    public function testMotsDePasseJamaisEnClair(): void
    {
        $this->call('POST', '/api/utilisateurs', 'directeur', ['email' => 'nouveau@jr-a.test', 'role' => 'secretariat', 'plainPassword' => 'Secret-en-clair-42']);
        self::assertResponseStatusCodeSame(201);

        $brut = json_encode($this->journal('entite=Utilisateur'), \JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('Secret-en-clair-42', $brut);
        self::assertStringNotContainsString('$2y$', $brut);
        self::assertStringNotContainsString('$argon', $brut);

        $creations = array_values(array_filter(
            $this->journal('entite=Utilisateur&evenement=creation'),
            static fn (array $e): bool => 'nouveau@jr-a.test' === ($e['changements']['email']['apres'] ?? null),
        ));
        self::assertCount(1, $creations);
        self::assertSame('***', $creations[0]['changements']['password']['apres']);
    }

    public function testConnexionsEtAccesReserveAuDirecteur(): void
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => 'comptable@jr-a.test', 'password' => 'mauvais-mot-de-passe'], ['HTTP_X_TENANT' => self::SLUG]);
        self::assertResponseStatusCodeSame(401);

        $echecs = $this->journal('evenement=echec_connexion');
        self::assertNotEmpty($echecs);
        self::assertSame('comptable@jr-a.test', $echecs[0]['acteurEmail']);
        $connexions = $this->journal('evenement=connexion&acteurEmail=directeur@jr-a.test');
        self::assertNotEmpty($connexions);

        $this->call('GET', '/api/journal', 'comptable');
        self::assertResponseStatusCodeSame(403);
    }

    /** @return list<array<string, mixed>> */
    private function journal(string $filtres): array
    {
        $donnees = $this->call('GET', '/api/journal?'.$filtres, 'directeur');
        self::assertResponseIsSuccessful();

        return $donnees['hydra:member'] ?? $donnees['member'];
    }

    /** @return array<string, mixed> */
    private function call(string $method, string $uri, string $profil, ?array $body = null, string $contentType = 'application/ld+json'): array
    {
        $this->client->request($method, $uri, [], [], [
            'CONTENT_TYPE' => $contentType,
            'HTTP_ACCEPT' => 'application/ld+json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens[$profil],
        ], null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function login(string $email): string
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => self::PASSWORD], ['HTTP_X_TENANT' => self::SLUG]);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true)['token'];
    }

    private function runCommand(string $name, array $input): int
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);

        return (new CommandTester($application->find($name)))->execute($input);
    }
}
