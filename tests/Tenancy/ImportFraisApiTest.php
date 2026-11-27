<?php

declare(strict_types=1);

namespace App\Tests\Tenancy;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Import CSV du barème des frais : aperçu, tout-ou-rien, montants à la française, mise à jour, droits. */
final class ImportFraisApiTest extends WebTestCase
{
    private const SLUG = 'impfrais_a';
    private const PASSWORD = 'Motdepasse-Test-1';

    private KernelBrowser $client;
    /** @var array<string, string> */
    private array $tokens = [];
    private string $anneeId;
    private string $annee;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        self::assertSame(0, $this->runCommand('tenant:create', ['slug' => self::SLUG, 'name' => 'École barème']));
        foreach (['directeur', 'secretariat'] as $role) {
            self::assertSame(0, $this->runCommand('tenant:user:create', [
                'slug' => self::SLUG, 'email' => $role.'@bar-a.test', 'role' => $role, '--password' => self::PASSWORD,
            ]));
            $this->tokens[$role] = $this->login($role.'@bar-a.test');
        }

        $this->creer('/api/niveaux', ['code' => '6E', 'libelle' => 'Sixième', 'ordre' => 1]);
        $this->annee = $this->creer('/api/annees_scolaires', ['libelle' => '2026-2027', 'dateDebut' => '2026-09-01', 'dateFin' => '2027-07-15']);
        $this->anneeId = basename($this->annee);
    }

    protected function tearDown(): void
    {
        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        parent::tearDown();
    }

    public function testApercuToutOuRienEtImport(): void
    {
        $mauvais = "libelle;montant;niveau;echeance\nInscription;50 000;;\nScolarité;150.000;Sixième;31/10/2026\nCantine;abc;;\nUniforme;8000;Terminale;\n";
        $apercu = $this->importer($mauvais, ['annee' => $this->anneeId], 'directeur');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, $apercu['valides']);
        self::assertSame([4, 5], array_column($apercu['erreurs'], 'ligne'));

        $this->importer($mauvais, ['annee' => $this->anneeId, 'confirmer' => '1'], 'directeur');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->nombreFrais());

        $bon = "libelle;montant;niveau;echeance\nInscription;50 000;;\nScolarité;150.000;Sixième;31/10/2026\n";
        $rapport = $this->importer($bon, ['annee' => $this->anneeId, 'confirmer' => '1'], 'directeur');
        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, $rapport['resume']['creees']);
        self::assertSame(2, $this->nombreFrais());

        // Réimport : une ligne inchangée, une mise à jour (montant), aucun doublon
        $suite = "libelle;montant;niveau;echeance\nInscription;50000;;\nScolarité;160000;6E;2026-10-31\n";
        $rapport = $this->importer($suite, ['annee' => $this->anneeId, 'confirmer' => '1'], 'directeur');
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $rapport['resume']['inchangees']);
        self::assertSame(1, $rapport['resume']['misesAJour']);
        self::assertSame(2, $this->nombreFrais());
    }

    public function testReserveAuDirecteur(): void
    {
        $this->importer("libelle;montant\nInscription;50000\n", ['annee' => $this->anneeId], 'secretariat');
        self::assertResponseStatusCodeSame(403);
    }

    private function nombreFrais(): int
    {
        $this->client->request('GET', '/api/frais', [], [], ['HTTP_ACCEPT' => 'application/ld+json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['directeur']]);
        $donnees = json_decode((string) $this->client->getResponse()->getContent(), true);

        return (int) ($donnees['hydra:totalItems'] ?? $donnees['totalItems']);
    }

    /**
     * @param array<string, string> $champs
     *
     * @return array<string, mixed>
     */
    private function importer(string $contenu, array $champs, string $profil): array
    {
        $chemin = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($chemin, $contenu);
        $this->client->request('POST', '/api/imports/frais', $champs, ['fichier' => new UploadedFile($chemin, 'frais.csv', 'text/csv', null, true)], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens[$profil],
            'HTTP_ACCEPT' => 'application/json',
        ]);
        @unlink($chemin);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function creer(string $uri, array $corps): string
    {
        $this->client->request('POST', $uri, [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
            'HTTP_ACCEPT' => 'application/ld+json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['directeur'],
        ], json_encode($corps, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, 'POST '.$uri);

        return json_decode((string) $this->client->getResponse()->getContent(), true)['@id'];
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
