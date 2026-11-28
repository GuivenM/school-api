<?php

declare(strict_types=1);

namespace App\Tests\Tenancy;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Identité de l'école, choix du modèle de bulletin et options, logo, aperçu PDF. Prérequis : extension GD (logo et PDF). */
final class FormatBulletinApiTest extends WebTestCase
{
    private const SLUG = 'format_a';
    private const PASSWORD = 'Motdepasse-Test-1';

    private KernelBrowser $client;
    /** @var array<string, string> */
    private array $tokens = [];
    private string $dossierDocuments;
    /** @var list<string> */
    private array $temporaires = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->dossierDocuments = self::$kernel->getProjectDir().'/var/documents_test';

        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        self::assertSame(0, $this->runCommand('tenant:create', ['slug' => self::SLUG, 'name' => 'École format']));
        foreach (['directeur', 'secretariat'] as $role) {
            self::assertSame(0, $this->runCommand('tenant:user:create', [
                'slug' => self::SLUG, 'email' => $role.'@fmt-a.test', 'role' => $role, '--password' => self::PASSWORD,
            ]));
            $this->tokens[$role] = $this->login($role.'@fmt-a.test');
        }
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

    public function testChoixDuModeleEtDesOptions(): void
    {
        $parametres = $this->json('GET', '/api/ecole/parametres', 'secretariat');
        self::assertResponseIsSuccessful('le personnel lit les paramètres');
        self::assertSame('compact', $parametres['bulletin']['modele'], 'les écoles existantes gardent le bulletin actuel');
        self::assertSame('École format', $parametres['identite']['nom']);
        self::assertSame(['compact', 'classique', 'detaille'], array_keys($parametres['bulletin']['modeles']));

        $this->json('PATCH', '/api/ecole/parametres', 'secretariat', ['bulletin' => ['modele' => 'classique']]);
        self::assertResponseStatusCodeSame(403, 'seul le directeur modifie');

        $modifie = $this->json('PATCH', '/api/ecole/parametres', 'directeur', [
            'identite' => ['pays' => 'République du Bénin', 'adresse' => '07 BP 155 Cotonou', 'telephone' => '+229 01 00 00 00 00', 'slogan' => 'Discipline-Travail-Succès'],
            'bulletin' => ['modele' => 'classique', 'options' => ['orientation' => 'paysage', 'signatures' => ['Le directeur', 'Le parent']]],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame('classique', $modifie['bulletin']['modele']);
        self::assertSame('paysage', $modifie['bulletin']['options']['orientation']);
        self::assertSame(['Le directeur', 'Le parent'], $modifie['bulletin']['options']['signatures']);
        self::assertTrue($modifie['bulletin']['options']['bilanClasse'], 'les options non modifiées viennent du modèle');
        self::assertSame('République du Bénin', $modifie['identite']['pays']);

        // Changer de modèle sans options repart des réglages du nouveau modèle
        $detaille = $this->json('PATCH', '/api/ecole/parametres', 'directeur', ['bulletin' => ['modele' => 'detaille']]);
        self::assertTrue($detaille['bulletin']['options']['detailEvaluations']);
        self::assertSame('portrait', $detaille['bulletin']['options']['orientation']);
    }

    public function testValeursInvalidesNeModifientRien(): void
    {
        foreach ([
            ['bulletin' => ['modele' => 'inconnu']],
            ['bulletin' => ['options' => ['inconnue' => true]]],
            ['bulletin' => ['options' => ['orientation' => 'diagonale']]],
            ['bulletin' => ['options' => ['bilanClasse' => 'oui']]],
            ['bulletin' => ['options' => ['tranches' => [['min' => 5, 'libelle' => 'Faible']]]]],
            ['identite' => ['email' => 'pas-un-email']],
        ] as $corps) {
            $this->json('PATCH', '/api/ecole/parametres', 'directeur', $corps);
            self::assertResponseStatusCodeSame(422, json_encode($corps, \JSON_UNESCAPED_UNICODE));
        }

        $parametres = $this->json('GET', '/api/ecole/parametres', 'directeur');
        self::assertSame('compact', $parametres['bulletin']['modele']);
        self::assertNull($parametres['identite']['email']);
    }

    public function testLogoEtApercuDesModeles(): void
    {
        $this->televerser('texte.png', 'ceci n\'est pas une image');
        self::assertResponseStatusCodeSame(422);

        ob_start();
        imagepng(imagecreatetruecolor(80, 80));
        $png = (string) ob_get_clean();
        $this->televerser('logo.png', $png);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/api/ecole/logo', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['secretariat']]);
        self::assertResponseIsSuccessful();
        self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));

        foreach (['compact', 'classique', 'detaille'] as $modele) {
            $this->client->request('POST', '/api/ecole/bulletin/apercu', [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['directeur'],
            ], json_encode(['modele' => $modele], \JSON_THROW_ON_ERROR));
            self::assertResponseIsSuccessful('aperçu '.$modele);
            self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());
        }

        $this->client->request('DELETE', '/api/ecole/logo', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['directeur']]);
        self::assertResponseStatusCodeSame(204);
        $this->client->request('GET', '/api/ecole/logo', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['directeur']]);
        self::assertResponseStatusCodeSame(404);
    }

    private function televerser(string $nom, string $contenu): void
    {
        $chemin = tempnam(sys_get_temp_dir(), 'logo');
        file_put_contents($chemin, $contenu);
        $this->temporaires[] = $chemin;
        $this->client->request('POST', '/api/ecole/logo', [], ['logo' => new UploadedFile($chemin, $nom, null, null, true)], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['directeur'],
            'HTTP_ACCEPT' => 'application/json',
        ]);
    }

    /** @return array<string, mixed> */
    private function json(string $method, string $uri, string $profil, ?array $corps = null): array
    {
        $this->client->request($method, $uri, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens[$profil],
        ], null === $corps ? null : json_encode($corps, \JSON_THROW_ON_ERROR));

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
