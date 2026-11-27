<?php

declare(strict_types=1);

namespace App\Tests\Tenancy;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Archivage de bulletins PDF : dépôt en lot (nom de fichier) ou unique, consultation, doublons, droits, suppression. */
final class BulletinsArchivesApiTest extends WebTestCase
{
    private const SLUG = 'archives_a';
    private const PASSWORD = 'Motdepasse-Test-1';
    private const PDF = "%PDF-1.4\n1 0 obj\n<< >>\nendobj\ntrailer\n<< >>\n%%EOF\n";

    private KernelBrowser $client;
    /** @var array<string, string> */
    private array $tokens = [];
    private string $eleveId;
    private string $dossierDocuments;
    /** @var list<string> */
    private array $temporaires = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->dossierDocuments = self::$kernel->getProjectDir().'/var/documents_test';

        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        self::assertSame(0, $this->runCommand('tenant:create', ['slug' => self::SLUG, 'name' => 'École archives']));
        foreach (['directeur', 'secretariat', 'comptable'] as $role) {
            self::assertSame(0, $this->runCommand('tenant:user:create', [
                'slug' => self::SLUG, 'email' => $role.'@arc-a.test', 'role' => $role, '--password' => self::PASSWORD,
            ]));
            $this->tokens[$role] = $this->login($role.'@arc-a.test');
        }

        $niveau = $this->creer('/api/niveaux', ['code' => '6E', 'libelle' => 'Sixième', 'ordre' => 1]);
        $annee = $this->creer('/api/annees_scolaires', ['libelle' => '2026-2027', 'dateDebut' => '2026-09-01', 'dateFin' => '2027-07-15']);
        $classe = $this->creer('/api/classes', ['annee' => $annee, 'niveau' => $niveau, 'libelle' => '6e A']);
        $eleve = $this->creer('/api/eleves', ['nom' => 'Koffi', 'prenoms' => 'Awa', 'sexe' => 'F', 'dateNaissance' => '2012-05-14']);
        $this->creer('/api/inscriptions', ['eleve' => $eleve, 'annee' => $annee, 'classe' => $classe, 'type' => 'nouvelle']);
        $this->eleveId = basename($eleve);
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaires as $chemin) {
            @unlink($chemin);
        }
        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        (new Filesystem())->remove($this->dossierDocuments);
        parent::tearDown();
    }

    public function testDepotEnLotConsultationEtSuppression(): void
    {
        $lot = [['2026-0001_2024-2025_T1.pdf', self::PDF], ['2026-0001_2024-2025_T2.pdf', 'ceci n\'est pas un pdf']];

        $apercu = $this->deposer($lot, [], 'secretariat');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $apercu['valides']);
        self::assertSame(1, $apercu['erreurs']);
        self::assertSame([], $this->liste('secretariat'), 'un aperçu n\'archive rien');

        $this->deposer($lot, ['confirmer' => '1'], 'secretariat');
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->liste('secretariat'), 'tout ou rien');

        $this->deposer([$lot[0]], ['confirmer' => '1'], 'secretariat');
        self::assertResponseStatusCodeSame(201);
        $archives = $this->liste('secretariat');
        self::assertCount(1, $archives);
        self::assertSame('1er trimestre', $archives[0]['periode']);
        self::assertSame('2024-2025', $archives[0]['annee']);

        $this->client->request('GET', '/api/bulletins-archives/'.$archives[0]['id'].'/fichier', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['secretariat']]);
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $this->client->getInternalResponse()->getContent());

        // Même élève, année et période : refusé
        $rapport = $this->deposer([$lot[0]], ['confirmer' => '1'], 'secretariat');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('déjà archivé', $rapport['resultats'][0]['messages'][0]);

        // Droits : le comptable ne dépose pas, le secrétariat ne supprime pas
        $this->deposer([$lot[0]], [], 'comptable');
        self::assertResponseStatusCodeSame(403);
        $this->supprimer($archives[0]['id'], 'secretariat');
        self::assertResponseStatusCodeSame(403);
        $this->supprimer($archives[0]['id'], 'directeur');
        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->liste('secretariat'));
    }

    public function testDepotDUnSeulFichier(): void
    {
        $this->deposer([['bulletin-scanne.pdf', self::PDF]], ['eleve' => '2026-0001', 'annee' => '2023-2024', 'periode' => 'annuel', 'classe' => '6e', 'confirmer' => '1'], 'directeur');
        self::assertResponseStatusCodeSame(201);

        $archives = $this->liste('directeur');
        self::assertCount(1, $archives);
        self::assertSame('Annuel', $archives[0]['periode']);
        self::assertSame('6e', $archives[0]['classe']);
    }

    /**
     * @param list<array{0: string, 1: string}> $fichiers nom et contenu
     * @param array<string, string>             $champs
     *
     * @return array<string, mixed>
     */
    private function deposer(array $fichiers, array $champs, string $profil): array
    {
        $envoyes = [];
        foreach ($fichiers as [$nom, $contenu]) {
            $chemin = tempnam(sys_get_temp_dir(), 'arc');
            file_put_contents($chemin, $contenu);
            $this->temporaires[] = $chemin;
            $envoyes[] = new UploadedFile($chemin, $nom, 'application/pdf', null, true);
        }
        $files = 1 === \count($envoyes) && isset($champs['eleve']) ? ['fichier' => $envoyes[0]] : ['fichiers' => $envoyes];

        $this->client->request('POST', '/api/bulletins-archives', $champs, $files, [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens[$profil],
            'HTTP_ACCEPT' => 'application/json',
        ]);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /** @return list<array<string, mixed>> */
    private function liste(string $profil): array
    {
        $this->client->request('GET', '/api/eleves/'.$this->eleveId.'/bulletins-archives', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens[$profil]]);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function supprimer(int $id, string $profil): void
    {
        $this->client->request('DELETE', '/api/bulletins-archives/'.$id, [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens[$profil]]);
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
