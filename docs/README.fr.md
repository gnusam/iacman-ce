# IaCMan CE en français

IaCMan CE est un inventaire auto-hébergé de l'infrastructure louée chez plusieurs fournisseurs : serveurs, machines dédiées, volumes, adresses IP, domaines, load balancers et applications, avec le coût de chacun. Il lit les API des fournisseurs, garde le résultat dans PostgreSQL et l'affiche dans un panel web en anglais, français et espagnol, avec trois thèmes de couleurs que chacun choisit dans le menu utilisateur (d'autres s'ajoutent, voir la [configuration](configuration.md#themes), en anglais). Il ne modifie jamais rien chez un fournisseur.

![Le tableau de bord, en anglais, avec un parc inventé](images/dashboard.jpg)

Version 0.x : l'API d'extension et le schéma de la base peuvent encore changer entre deux versions mineures. La documentation complète est en anglais dans le [README](../README.md).

L'image publiée est construite pour `linux/amd64` seulement. Sur une machine arm64 (Raspberry Pi, hôte Apple silicon qui fait tourner des containers Linux), construisez l'image en local avec `docker compose up -d --build`, comme dans le démarrage.

## Démarrage

Il faut Docker avec le plugin Compose, `git`, `openssl` et un token d'API en lecture seule chez un fournisseur (ici Hetzner Cloud).

```sh
git clone https://github.com/gnusam/iacman-ce.git
cd iacman-ce
cp .env.example .env
sed -i.bak "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env
sed -i.bak "s|^POSTGRES_PASSWORD=.*|POSTGRES_PASSWORD=$(openssl rand -hex 24)|" .env
rm .env.bak
```

Ouvrir `.env`, retirer le `#` devant `HCLOUD_TOKEN=` et coller le token après le signe égal. Si le port 8080 est pris, changer `IACMAN_PORT` dans le même fichier. Puis :

```sh
docker compose up -d --build
docker compose exec app php artisan iacman:create-admin vous@example.com
```

La seconde commande demande un mot de passe d'au moins 12 caractères, deux fois, sans l'afficher. Le panel est sur <http://localhost:8080/admin>. `docker compose exec app php artisan iacman:collect` lance la première collecte sans attendre l'heure suivante.

Pour utiliser l'image publiée au lieu de la construire, renseignez `IACMAN_IMAGE` dans `.env` et omettez `--build` :

```sh
echo 'IACMAN_IMAGE=ghcr.io/gnusam/iacman:0.1.0' >> .env
docker compose up -d
```

Compose télécharge l'image et ne construit rien. S'il ne peut pas la télécharger (mauvais tag, pas de réseau, hôte arm64), il retombe sur la construction depuis les sources : une ligne `Building` dans la sortie indique ce qui s'est passé. Fixez un tag de version plutôt que `latest`.

## À savoir

- Les secrets passent uniquement par l'environnement Docker. Chaque variable d'intégration accepte une variante `_FILE` qui donne le chemin d'un fichier (secret Docker) ; `APP_KEY` et `POSTGRES_PASSWORD` n'en ont pas et se lisent dans `.env`. Ne passez pas un mot de passe par `docker exec -e` : il est visible dans `ps` ; utilisez `_FILE` ou la saisie au prompt.
- Il n'y a pas de rôles : tout compte voit et modifie tout. La connexion est un email et un mot de passe locaux.
- Seul Hetzner Cloud renvoie des prix ; pour les autres fournisseurs, le coût se saisit à la main sur la ressource, et une valeur saisie n'est jamais écrasée par une collecte. Prévu, sans date : importer les factures électroniques des fournisseurs (Factur-X / ZUGFeRD, UBL, CII) pour rapprocher leurs lignes des ressources et montrer les écarts de coût (voir la [roadmap](../README.md#roadmap), en anglais).
- Le verrou d'inventaire est un advisory lock PostgreSQL : il ne fonctionne pas derrière un pooler en mode transaction (PgBouncer `pool_mode = transaction`).
- Le container parle en HTTP simple sur 127.0.0.1 : placez un reverse proxy avec TLS devant et déclarez-le dans `TRUSTED_PROXIES` (voir [configuration.md](configuration.md#behind-a-reverse-proxy)).

Les variables de chaque fournisseur et les commandes planifiées sont décrites dans [configuration.md](configuration.md), l'écriture d'une extension dans [extending.md](extending.md).
