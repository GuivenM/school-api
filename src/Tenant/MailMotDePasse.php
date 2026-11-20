<?php

declare(strict_types=1);

namespace App\Tenant;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/** Emails liés aux mots de passe. Un échec d'envoi est journalisé mais ne bloque jamais la requête. */
final class MailMotDePasse
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(MAILER_FROM)%')]
        private readonly string $expediteur,
    ) {
    }

    public function invitation(string $destinataire, ?string $nom, string $ecole, string $lien): bool
    {
        return $this->envoyer($destinataire, sprintf('Invitation — %s', $ecole), sprintf(
            "Bonjour%s,\n\nVous êtes invité(e) à administrer l'école « %s ».\nDéfinissez votre mot de passe grâce à ce lien (valable 7 jours, usage unique) :\n\n%s\n",
            null === $nom ? '' : ' '.$nom,
            $ecole,
            $lien,
        ));
    }

    public function reinitialisation(string $destinataire, string $ecole, string $lien): bool
    {
        return $this->envoyer($destinataire, sprintf('Réinitialisation du mot de passe — %s', $ecole), sprintf(
            "Bonjour,\n\nVous avez demandé à réinitialiser votre mot de passe pour « %s ».\nUtilisez ce lien (valable 1 heure, usage unique) :\n\n%s\n\nSi vous n'êtes pas à l'origine de cette demande, ignorez ce message : votre mot de passe actuel reste valable.\n",
            $ecole,
            $lien,
        ));
    }

    private function envoyer(string $destinataire, string $sujet, string $texte): bool
    {
        try {
            $this->mailer->send((new Email())->from($this->expediteur)->to($destinataire)->subject($sujet)->text($texte));

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Envoi d\'email échoué', ['exception' => $e]);

            return false;
        }
    }
}
