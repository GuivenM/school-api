# Sécurité de la connexion

## Limitation des tentatives
- `POST /api/login` et `POST /admin/login` sont limités par **email + IP** : `LOGIN_MAX_ATTEMPTS` tentatives (5 par défaut) sur 15 minutes, et un plafond par IP, tous emails confondus (`LOGIN_MAX_ATTEMPTS_IP`, 25 par défaut). Au-delà, la connexion est refusée (`401`), même avec le bon mot de passe, jusqu'à la fin de la fenêtre. Une connexion réussie remet le compteur « email + IP » à zéro.
- `POST /api/mot-de-passe/demande` est limité par IP : `LOGIN_MAX_ATTEMPTS` demandes par heure (`429` + `Retry-After` au-delà).
- Le jeton de définition de mot de passe (64 caractères hexadécimaux aléatoires) est stocké haché, à usage unique, valable 7 jours (invitation) ou 1 heure (mot de passe oublié). Toute nouvelle émission invalide les précédents.

## Réglages de production
- **Cache partagé** : les compteurs vivent dans le cache applicatif (`cache.rate_limiter`). Avec plusieurs serveurs, configurez un cache commun (Redis, voir `config/packages/cache.yaml`), sinon chaque serveur compte séparément.
- **IP réelle** : derrière un proxy ou un répartiteur de charge, déclarez-le (`framework.trusted_proxies`), sinon toutes les requêtes semblent venir de l'IP du proxy et sont limitées ensemble.
- **Emails** : `MAILER_DSN` (déclaré par `symfony/mailer`) et `MAILER_FROM`, à placer dans les secrets (`php bin/console secrets:set MAILER_DSN`). Sans `MAILER_DSN` réel, aucun email ne part (`null://null`) ; le lien d'invitation reste renvoyé par l'API.
- **Tests** : `.env.test` fixe `LOGIN_MAX_ATTEMPTS` et `LOGIN_MAX_ATTEMPTS_IP` à 100000 ; seul `LoginThrottlingTest` l'abaisse.
