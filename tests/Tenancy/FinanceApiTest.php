<?php

declare(strict_types=1);

namespace App\Tests\Tenancy;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Frais, remises, paiements, impayés et reçus. Prérequis : clés JWT, base centrale de test, dompdf (reçu PDF). */
final class FinanceApiTest extends WebTestCase
{
    private const SLUG = 'finance_a';
    private const PASSWORD = 'Motdepasse-Test-1';

    private KernelBrowser $client;
    /** @var array<string, string> */
    private array $tokens = [];
    private string $annee;
    private string $classe;
    private string $inscription;
    private string $fraisInscription;
    private string $fraisScolarite;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        self::assertSame(0, $this->runCommand('tenant:create', ['slug' => self::SLUG, 'name' => 'École finance']));
        foreach (['directeur', 'secretariat', 'comptable'] as $role) {
            self::assertSame(0, $this->runCommand('tenant:user:create', [
                'slug' => self::SLUG, 'email' => $role.'@fin-a.test', 'role' => $role, '--password' => self::PASSWORD,
            ]));
            $this->tokens[$role] = $this->login($role.'@fin-a.test');
        }

        $niveau = $this->create('/api/niveaux', ['code' => '6E', 'libelle' => 'Sixième', 'ordre' => 1]);
        $this->annee = $this->create('/api/annees_scolaires', ['libelle' => '2026-2027', 'dateDebut' => '2026-09-01', 'dateFin' => '2027-07-15']);
        $this->classe = $this->create('/api/classes', ['annee' => $this->annee, 'niveau' => $niveau, 'libelle' => '6e A']);
        $eleve = $this->create('/api/eleves', ['nom' => 'Koffi', 'prenoms' => 'Awa', 'sexe' => 'F', 'dateNaissance' => '2012-05-14']);
        $this->inscription = $this->create('/api/inscriptions', ['eleve' => $eleve, 'annee' => $this->annee, 'classe' => $this->classe, 'type' => 'nouvelle']);

        $this->fraisInscription = $this->create('/api/frais', ['annee' => $this->annee, 'libelle' => 'Inscription', 'montant' => 50000]);
        $this->fraisScolarite = $this->create('/api/frais', ['annee' => $this->annee, 'niveau' => $niveau, 'libelle' => 'Scolarité', 'montant' => 150000, 'echeance' => '2026-10-31']);
    }

    protected function tearDown(): void
    {
        $this->runCommand('tenant:delete', ['slug' => self::SLUG, '--force' => true]);
        parent::tearDown();
    }

    public function testDroitsParRole(): void
    {
        $this->call('POST', '/api/frais', 'comptable', ['annee' => $this->annee, 'libelle' => 'Cantine', 'montant' => 1000]);
        self::assertResponseStatusCodeSame(403, 'le comptable ne fixe pas les tarifs');

        $this->call('GET', '/api/frais', 'secretariat');
        self::assertResponseIsSuccessful('le secrétariat consulte le barème');
        $this->call('GET', '/api/paiements', 'secretariat');
        self::assertResponseStatusCodeSame(403, 'le secrétariat ne voit pas les paiements');
        $this->call('POST', '/api/paiements', 'secretariat', $this->paiement(1000));
        self::assertResponseStatusCodeSame(403, 'le secrétariat n\'encaisse pas');
    }

    public function testPaiementsSituationImpayesEtAnnulation(): void
    {
        $this->create('/api/remises', ['inscription' => $this->inscription, 'frais' => $this->fraisScolarite, 'montant' => 20000, 'motif' => 'Bourse'], 'directeur');

        // Dû : 50 000 + 150 000 − 20 000 = 180 000
        $situation = $this->call('GET', $this->inscription.'/situation-financiere', 'comptable');
        self::assertResponseIsSuccessful();
        self::assertSame(180000, $situation['total']['du']);
        self::assertSame(180000, $situation['total']['reste']);

        // Paiement partiel, reçu numéroté
        $p1 = $this->call('POST', '/api/paiements', 'comptable', $this->paiement(30000));
        self::assertResponseStatusCodeSame(201);
        self::assertSame('REC-2026-000001', $p1['numero']);
        self::assertSame(20000, $p1['resteLigne']);

        // Dépassement refusé, puis solde de la ligne
        $this->call('POST', '/api/paiements', 'comptable', $this->paiement(30000));
        self::assertResponseStatusCodeSame(422);
        $this->call('POST', '/api/paiements', 'comptable', $this->paiement(20000));
        self::assertResponseStatusCodeSame(201);
        $this->call('POST', '/api/paiements', 'comptable', ['montant' => 100000, 'frais' => $this->fraisScolarite] + $this->paiement(1));
        self::assertResponseStatusCodeSame(201);

        // Impayés : 180 000 − 150 000 = 30 000 restants
        $impayes = $this->call('GET', $this->annee.'/impayes', 'comptable');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $impayes['effectifImpayes']);
        self::assertSame(30000, $impayes['totaux']['reste']);

        // Reçu PDF
        $this->client->request('GET', '/api/paiements/'.$p1['id'].'/recu.pdf', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['comptable'], 'HTTP_ACCEPT' => '*/*']);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());

        // Annulation : directeur seul, motif obligatoire, une seule fois ; la dette réapparaît
        $this->call('POST', '/api/paiements/'.$p1['id'].'/annuler', 'comptable', ['motif' => 'Erreur de saisie']);
        self::assertResponseStatusCodeSame(403);
        $this->call('POST', '/api/paiements/'.$p1['id'].'/annuler', 'directeur', ['motif' => '']);
        self::assertResponseStatusCodeSame(422);
        $this->call('POST', '/api/paiements/'.$p1['id'].'/annuler', 'directeur', ['motif' => 'Erreur de saisie']);
        self::assertResponseIsSuccessful();
        $this->call('POST', '/api/paiements/'.$p1['id'].'/annuler', 'directeur', ['motif' => 'Encore']);
        self::assertResponseStatusCodeSame(409);

        $situation = $this->call('GET', $this->inscription.'/situation-financiere', 'comptable');
        self::assertSame(60000, $situation['total']['reste'], '30 000 + 30 000 annulés');
    }

    /** @return array<string, mixed> paiement de base sur la ligne « Inscription » */
    private function paiement(int $montant): array
    {
        return ['inscription' => $this->inscription, 'frais' => $this->fraisInscription, 'montant' => $montant, 'mode' => 'especes', 'verseur' => 'Mme Koffi'];
    }

    private function create(string $uri, array $body, string $profil = 'directeur'): string
    {
        $data = $this->call('POST', $uri, $profil, $body);
        self::assertResponseStatusCodeSame(201, sprintf('POST %s : %s', $uri, json_encode($data, \JSON_UNESCAPED_UNICODE)));

        return $data['@id'];
    }

    /** @return array<string, mixed> */
    private function call(string $method, string $uri, string $profil, ?array $body = null): array
    {
        $this->client->request($method, $uri, [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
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
