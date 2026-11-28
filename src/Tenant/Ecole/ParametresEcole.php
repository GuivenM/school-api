<?php

declare(strict_types=1);

namespace App\Tenant\Ecole;

use App\Tenant\Archive\DocumentsStockage;
use App\Tenant\Bulletin\FormatBulletin;
use App\Tenant\Bulletin\ModelesBulletin;
use App\Tenant\Entity\Parametre;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Identité de l'école (nom, pays, adresse, téléphone, email, slogan, logo) et format de ses bulletins, stockés dans les
 * paramètres de sa base. L'identité sert aux en-têtes des documents (bulletins, fiches, reçus).
 */
final class ParametresEcole
{
    private const CLES = ['pays' => 'ecole_pays', 'adresse' => 'ecole_adresse', 'telephone' => 'ecole_telephone', 'email' => 'ecole_email', 'slogan' => 'ecole_slogan'];
    private const LONGUEURS = ['nom' => 150, 'pays' => 100, 'adresse' => 200, 'telephone' => 100, 'email' => 150, 'slogan' => 120];
    private const LOGO_MAX_OCTETS = 500_000;
    private const LOGO_MAX_PIXELS = 2000;

    public function __construct(
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $em,
        private readonly DocumentsStockage $stockage,
    ) {
    }

    /** @return array<string, mixed> */
    public function identite(): array
    {
        return [
            'nom' => $this->valeur('nom_ecole') ?? '',
            'pays' => $this->valeur(self::CLES['pays']),
            'adresse' => $this->valeur(self::CLES['adresse']),
            'telephone' => $this->valeur(self::CLES['telephone']),
            'email' => $this->valeur(self::CLES['email']),
            'slogan' => $this->valeur(self::CLES['slogan']),
            'logo' => null !== $this->valeur('ecole_logo'),
        ];
    }

    /**
     * @param array<string, mixed> $donnees nom, pays, adresse, telephone, email, slogan (chaîne vide = effacer)
     *
     * @return list<string> erreurs (rien n'est enregistré s'il y en a)
     */
    public function modifierIdentite(array $donnees): array
    {
        $erreurs = [];
        $valeurs = [];
        foreach ($donnees as $champ => $valeur) {
            if (!\is_string($champ) || !isset(self::LONGUEURS[$champ])) {
                $erreurs[] = sprintf('Champ inconnu : « %s ».', \is_string($champ) ? $champ : '?');
                continue;
            }
            if (null !== $valeur && !\is_string($valeur)) {
                $erreurs[] = sprintf('%s : texte attendu.', $champ);
                continue;
            }
            $texte = null === $valeur ? '' : trim($valeur);
            if (mb_strlen($texte) > self::LONGUEURS[$champ]) {
                $erreurs[] = sprintf('%s : %d caractères au plus.', $champ, self::LONGUEURS[$champ]);
            } elseif ('nom' === $champ && '' === $texte) {
                $erreurs[] = 'nom : obligatoire.';
            } elseif ('email' === $champ && '' !== $texte && false === filter_var($texte, \FILTER_VALIDATE_EMAIL)) {
                $erreurs[] = 'email : adresse invalide.';
            } else {
                $valeurs[$champ] = '' === $texte ? null : $texte;
            }
        }
        if ([] !== $erreurs) {
            return $erreurs;
        }

        foreach ($valeurs as $champ => $valeur) {
            $this->definir('nom' === $champ ? 'nom_ecole' : self::CLES[$champ], $valeur);
        }
        $this->em->flush();

        return [];
    }

    public function formatBulletin(): FormatBulletin
    {
        $modele = $this->valeur('bulletin_modele') ?? ModelesBulletin::DEFAUT;

        return FormatBulletin::pour($modele, $this->surcharges());
    }

    /** @return array<string, mixed> options que l'école a modifiées par rapport au modèle */
    public function surcharges(): array
    {
        $brut = $this->valeur('bulletin_options');
        $options = null === $brut ? [] : json_decode($brut, true);

        return \is_array($options) ? ModelesBulletin::valider($options)[0] : [];
    }

    /**
     * @param array<string, mixed>|null $options surcharges complètes (remplacent les précédentes ; {} remet le modèle d'origine)
     *
     * @return list<string> erreurs (rien n'est enregistré s'il y en a)
     */
    public function modifierBulletin(?string $modele, ?array $options): array
    {
        $erreurs = [];
        if (null !== $modele && !ModelesBulletin::existe($modele)) {
            $erreurs[] = sprintf('modele : « %s » inconnu (%s).', $modele, implode(', ', array_keys(ModelesBulletin::modeles())));
        }
        $propres = null;
        if (null !== $options) {
            [$propres, $erreursOptions] = ModelesBulletin::valider($options);
            $erreurs = [...$erreurs, ...$erreursOptions];
        }
        if ([] !== $erreurs) {
            return $erreurs;
        }

        if (null !== $modele) {
            $this->definir('bulletin_modele', $modele);
            if (null === $propres) {
                $this->definir('bulletin_options', null); // nouveau modèle sans surcharges : on repart de ses réglages
            }
        }
        if (null !== $propres) {
            $this->definir('bulletin_options', [] === $propres ? null : json_encode($propres, \JSON_UNESCAPED_UNICODE));
        }
        $this->em->flush();

        return [];
    }

    /**
     * Données prêtes pour les gabarits PDF : format, options, identité et logo en « data URI » (le PDF n'a aucun accès réseau).
     *
     * @return array<string, mixed>
     */
    public function configurationPdf(FormatBulletin $format): array
    {
        return ['modele' => $format->modele, 'options' => $format->options, 'identite' => $this->identitePdf()];
    }

    /**
     * Identité de l'école avec le logo en « data URI » (pour les en-têtes PDF de tous les documents).
     *
     * @return array<string, mixed>
     */
    public function identitePdf(): array
    {
        $identite = $this->identite();
        $logo = $this->logoContenu();
        $identite['logoUri'] = null === $logo ? null : sprintf('data:%s;base64,%s', $logo['type'], base64_encode($logo['contenu']));

        return $identite;
    }

    /** @return list<string> erreurs */
    public function definirLogo(UploadedFile $fichier): array
    {
        if (!$fichier->isValid()) {
            return ['Fichier non reçu correctement.'];
        }
        if ($fichier->getSize() > self::LOGO_MAX_OCTETS) {
            return ['Logo trop volumineux (500 Ko au maximum).'];
        }
        $infos = @getimagesize($fichier->getPathname());
        if (false === $infos || !\in_array($infos[2], [\IMAGETYPE_PNG, \IMAGETYPE_JPEG], true)) {
            return ['Le logo doit être une image PNG ou JPEG.'];
        }
        if ($infos[0] > self::LOGO_MAX_PIXELS || $infos[1] > self::LOGO_MAX_PIXELS) {
            return [sprintf('Logo trop grand (%d × %d pixels au maximum).', self::LOGO_MAX_PIXELS, self::LOGO_MAX_PIXELS)];
        }

        $cle = $this->stockage->nouvelleCle('logo', \IMAGETYPE_PNG === $infos[2] ? 'png' : 'jpg');
        $this->stockage->ecrire($cle, $fichier->getPathname());
        $ancien = $this->valeur('ecole_logo');
        $this->definir('ecole_logo', $cle);
        $this->em->flush();
        if (null !== $ancien) {
            $this->stockage->supprimer($ancien);
        }

        return [];
    }

    public function supprimerLogo(): void
    {
        $ancien = $this->valeur('ecole_logo');
        if (null === $ancien) {
            return;
        }
        $this->definir('ecole_logo', null);
        $this->em->flush();
        $this->stockage->supprimer($ancien);
    }

    /** @return array{contenu: string, type: string}|null */
    public function logoContenu(): ?array
    {
        $cle = $this->valeur('ecole_logo');
        if (null === $cle) {
            return null;
        }
        try {
            $contenu = stream_get_contents($this->stockage->lire($cle));
        } catch (\Throwable) {
            return null; // fichier perdu : les documents s'impriment sans logo
        }

        return false === $contenu ? null : ['contenu' => $contenu, 'type' => str_ends_with($cle, '.png') ? 'image/png' : 'image/jpeg'];
    }

    public function valeur(string $cle): ?string
    {
        $valeur = $this->em->find(Parametre::class, $cle)?->getValeur();

        return '' === $valeur ? null : $valeur;
    }

    private function definir(string $cle, ?string $valeur): void
    {
        $parametre = $this->em->find(Parametre::class, $cle);
        if (null === $parametre) {
            $this->em->persist(new Parametre($cle, $valeur));
        } else {
            $parametre->setValeur($valeur);
        }
    }
}
