<?php

declare(strict_types=1);

namespace App\Tenant\Archive;

use App\Tenancy\TenantContext;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Stockage des documents de l'école (bulletins PDF archivés) : dossier DOCUMENTS_DIR du serveur, un sous-dossier par école.
 * Ces fichiers ne font PAS partie des sauvegardes de bases de données : incluez ce dossier dans les sauvegardes du serveur.
 */
final class DocumentsStockage
{
    private ?FilesystemOperator $systeme = null;

    public function __construct(
        #[Autowire('%env(DOCUMENTS_DIR)%')]
        private readonly string $dossier,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $racineProjet,
        private readonly TenantContext $tenantContext,
    ) {
    }

    /** Nouvelle clé de stockage (non devinable) dans le dossier de l'école active. */
    public function nouvelleCle(string $categorie, string $extension = 'pdf'): string
    {
        if (1 !== preg_match('/^[a-z0-9]{2,4}$/', $extension)) {
            throw new \LogicException('Extension de document invalide.');
        }

        $slug = $this->tenantContext->getSlug();
        if (null === $slug || 1 !== preg_match('/^[a-z0-9_]+$/', $slug)) {
            throw new \LogicException('Aucune école active : stockage de document impossible.');
        }

        return sprintf('%s/%s/%s.%s', $slug, $categorie, bin2hex(random_bytes(16)), $extension);
    }

    public function ecrire(string $cle, string $fichierLocal): void
    {
        $flux = fopen($fichierLocal, 'rb');
        if (false === $flux) {
            throw new \RuntimeException('Fichier déposé illisible.');
        }
        try {
            $this->systeme()->writeStream($cle, $flux);
        } finally {
            fclose($flux);
        }
    }

    /** @return resource */
    public function lire(string $cle)
    {
        return $this->systeme()->readStream($cle);
    }

    public function supprimer(string $cle): void
    {
        if ($this->systeme()->fileExists($cle)) {
            $this->systeme()->delete($cle);
        }
    }

    private function systeme(): FilesystemOperator
    {
        if (null === $this->systeme) {
            $dossier = '' === trim($this->dossier) ? 'var/documents' : trim($this->dossier);
            $chemin = 1 === preg_match('#^([a-zA-Z]:[\\\\/]|/)#', $dossier) ? $dossier : $this->racineProjet.'/'.$dossier;
            $this->systeme = new Filesystem(new LocalFilesystemAdapter($chemin));
        }

        return $this->systeme;
    }
}
