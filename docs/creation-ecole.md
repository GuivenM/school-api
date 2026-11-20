# Mise en service d'une école (API plateforme)

Toutes les routes `/admin/*` demandent le jeton d'un super-admin (`POST /admin/login`, créé avec `php bin/console admin:create`).

| Étape | Route | Corps | Réponses |
|---|---|---|---|
| Créer l'école | `POST /admin/tenants` | `{"slug": "ecole_demo", "name": "École Démo"}` | `201` ; `422` slug/nom invalide ; `409` existe déjà ; `503` échec (rien n'est laissé à moitié créé) |
| Inviter le directeur | `POST /admin/tenants/{slug}/invitation` | `{"email": "...", "nom": "...", "prenoms": "..."}` | `201` + `lien` ; `404` école inconnue ; `409` école inactive ou compte déjà actif ; `422` email invalide |
| Suspendre | `POST /admin/tenants/{slug}/suspendre` | — | `200` ; `404` ; `409` si création en cours |
| Réactiver | `POST /admin/tenants/{slug}/reactiver` | — | `200` ; `409` si l'école n'est pas suspendue |

- Le slug sert de nom de base (`school_<slug>`) et d'identifiant de connexion (`X-Tenant`) : 3 à 28 caractères, minuscules, chiffres et `_`, première lettre obligatoire.
- La création est synchrone (quelques secondes) : base dédiée, utilisateur MySQL limité à cette base, migrations, paramètres de départ.
- Une école **suspendue** n'est plus joignable : la connexion répond `404` et les jetons déjà émis `401`. Les données sont conservées ; la réactivation rétablit tout.

## Invitation du directeur

1. `POST /admin/tenants/{slug}/invitation` crée le compte `directeur` avec un mot de passe inutilisable et renvoie un `lien` à usage unique, valable 7 jours :
   `<APP_FRONTEND_URL>/definir-mot-de-passe?ecole=<slug>&token=<jeton>`.
   Le jeton n'est stocké que sous forme d'empreinte SHA-256 ; il n'est jamais renvoyé une seconde fois.
   Le même lien est envoyé par email au directeur (`emailEnvoye` indique si l'envoi a réussi ; sinon le super-admin transmet le `lien` lui-même).
2. L'application web lit `ecole` et `token` dans le lien, puis appelle (sans jeton de connexion, avec l'en-tête `X-Tenant: <slug>`) :
   `POST /api/mot-de-passe/definir` `{"token": "...", "password": "..."}` (10 caractères minimum).
   Réponses : `204` succès ; `400` lien invalide, expiré ou déjà utilisé ; `422` mot de passe trop court.
3. Le directeur se connecte ensuite normalement (`POST /api/login`).

- Rappeler la route d'invitation avec le même email émet un **nouveau lien** (l'ancien est invalidé) tant que le directeur n'a pas défini son mot de passe. Après cela, elle répond `409` : le super-admin ne peut pas reprendre un compte actif ni voir de données scolaires.
- Un compte déjà existant (créé par console ou par le directeur) ne peut pas être « réinvité ».

## Mot de passe oublié
`POST /api/mot-de-passe/demande` `{"email": "..."}` avec l'en-tête `X-Tenant` : répond toujours `202` (que le compte existe ou non, pour ne pas révéler les comptes) ; si le compte est actif, un lien valable 1 heure est envoyé par email. Il se consomme avec `POST /api/mot-de-passe/definir`, comme l'invitation. Limite : voir `docs/securite-connexion.md`.
