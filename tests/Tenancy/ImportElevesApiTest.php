<?php

declare(strict_types=1);

namespace App\Tests\Tenancy;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Import CSV des élèves : aperçu, tout-ou-rien, encodage Windows-1252, réinscription, droits. Le format .xlsx n'est pas couvert ici. */
final class ImportElevesApiTest extends WebTestCase
{
    private const SLUG = 'import_a';
    private const PASSWORD = 'Motdepasse-Test-1';

    private KernelBrowser $client;
    /** @var array<string, string> */
    private array $tokens = [];
    private string $anneeId;
    /** @var list<string> */
    private array $fichiers = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        self::assertSame(0, $this->runCommand('tenant:create', ['slug' => self::SLUG, 'name' => 'École import']));
        foreach (['directeur', 'secretariat', 'comptable'] as $role) {
            self::assertSame(0, $this->runCommand('tenant:user:create', [
                'slug' => self::SLUG, 'email' => $role.'@imp-a.test', 'role' => $role, '--password' => self::PASSWORD,
            ]));
            $this->tokens[$role] = $this->login($role.'@imp-a.test');
        }

        $niveau = $this->creer('/api/niveaux', ['code' => '6E', 'libelle' => 'Sixième', 'ordre' => 1]);
        $annee = $this->creer('/api/annees_scolaires', ['libelle' => '2026-2027', 'dateDebut' => '2026-09-01', 'dateFin' => '2027-07-15']);
        $this->creer('/api/classes', ['annee' => $annee, 'niveau' => $niveau, 'libelle' => '6e A']);
        $this->anneeId = basename($annee);
    }

    protected function tearDown(): void
    {
        foreach ($this->fichiers as $chemin) {
            @unlink($chemin);
        }
        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        parent::tearDown();
    }

    public function testApercuEtToutOuRien(): void
    {
        $csv = "nom;prenoms;sexe;date_naissance;classe\nKoffi;Awa;F;14/05/2012;6e A\nDossou;Marc;M;2011-11-02;6e A\nZinsou;Paul;X;01/01/2012;6e A\n";

        $apercu = $this->importer($csv, ['annee' => $this->anneeId], 'secretariat');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, $apercu['valides']);
        self::assertFalse($apercu['importe']);
        self::assertSame(4, $apercu['erreurs'][0]['ligne'], 'ligne 4 du fichier : l\'en-tête est la ligne 1');
        self::assertSame(0, $this->nombreEleves());

        $this->importer($csv, ['annee' => $this->anneeId, 'confirmer' => '1'], 'secretariat');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->nombreEleves(), 'une ligne invalide empêche toute écriture');
    }

    public function testImportWindows1252PuisReinscription(): void
    {
        $csv = mb_convert_encoding("Nom;Prénom(s);Genre;Date de naissance;Classe\nAdjovi;Élodie;Fille;03/02/2012;6e A\nHounkpè;Marc;Garçon;2011-09-09;6e A\n", 'Windows-1252', 'UTF-8');

        $rapport = $this->importer($csv, ['annee' => $this->anneeId, 'confirmer' => '1'], 'secretariat');
        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, $rapport['resume']['nouveauxEleves']);
        self::assertSame(2, $rapport['resume']['inscriptions']);

        $eleves = $this->get('/api/eleves');
        self::assertSame(2, $eleves['hydra:totalItems'] ?? $eleves['totalItems']);
        $liste = $eleves['hydra:member'] ?? $eleves['member'];
        $prenoms = array_column($liste, 'prenoms');
        self::assertContains('Élodie', $prenoms, 'l\'encodage Windows-1252 est converti');
        $matricules = array_column($liste, 'matricule');
        sort($matricules);
        self::assertSame(['2026-0001', '2026-0002'], $matricules);

        // Le même fichier une seconde fois : élèves connus et déjà inscrits cette année
        $this->importer($csv, ['annee' => $this->anneeId, 'confirmer' => '1'], 'secretariat');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(2, $this->nombreEleves());
    }

    public function testDroitsEtColonnes(): void
    {
        $csv = "nom;prenoms\nKoffi;Awa\n";

        $this->importer($csv, [], 'comptable');
        self::assertResponseStatusCodeSame(403);

        $erreur = $this->importer($csv, [], 'secretariat');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Colonnes manquantes', $erreur['error']);

        $this->client->request('GET', '/api/imports/eleves/modele.csv', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['secretariat']]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('nom;prenoms;sexe', (string) $this->client->getResponse()->getContent());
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
        $this->fichiers[] = $chemin;

        $this->client->request('POST', '/api/imports/eleves', $champs, ['fichier' => new UploadedFile($chemin, 'eleves.csv', 'text/csv', null, true)], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens[$profil],
            'HTTP_ACCEPT' => 'application/json',
        ]);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function nombreEleves(): int
    {
        $eleves = $this->get('/api/eleves');

        return (int) ($eleves['hydra:totalItems'] ?? $eleves['totalItems']);
    }

    /** @return array<string, mixed> */
    private function get(string $uri): array
    {
        $this->client->request('GET', $uri, [], [], ['HTTP_ACCEPT' => 'application/ld+json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['secretariat']]);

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
