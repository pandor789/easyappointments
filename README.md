# Easy!Appointments LAB — paquet YunoHost de préproduction OWAVI

Ce paquet est dérivé du paquet officiel [YunoHost-Apps/easyappointments_ynh](https://github.com/YunoHost-Apps/easyappointments_ynh) (GPL-3.0). Le code applicatif est fixé au commit CalDAV testé `6f85f2b13d00e1091eb1f4537b18b75f75c6c743` de `pandor789/easyappointments`. Le paquet ne désactive pas la protection SSRF.

## Périmètre et précautions

- ID YunoHost **easyappointments-lab** (et non easyappointments), utilisateur système distinct, répertoire `/var/www/easyappointments-lab`, base MariaDB distincte allouée par YunoHost.
- Ne jamais exécuter `yunohost app upgrade easyappointments -u ...` avec ce paquet. Ne pas utiliser le domaine de production `rdv.owavi.com`.
- Domaine racine dédié : par exemple `rdv-test.owavi.com` (à créer/valider au préalable dans YunoHost, sans changer l'URL de production).
- Accès réservé aux admins par défaut. Aucune copie de clients, rendez-vous, credentials ou base de production.
- PHP 8.5, comme le paquet YunoHost 1.6.0~ynh2 de production. Le workflow teste le fork avec PHP 8.5 et le ZIP prêt à installer sur MariaDB 10.11. Le paquet n'est pas encore certifié via YunoHost package_check/LXC.
- Les tâches systemd sont installées mais désactivées. Leur exécution requiert en plus une approbation explicite. SMTP configuré vers `mail.invalid` avant mise en place d'un serveur de test.

## Installation initiale

Attendre la publication de la release LAB et le checksum final non nul dans manifest.toml.
Ne pas utiliser le paquet de production pour cette installation.

La branche `yunohost-lab` contient le paquet YunoHost (dépôt identique, arbre indépendant du code source).
Installer en SSH avec une URL pointant vers le commit du paquet validé, ou depuis le webadmin.
Exemple après avoir créé le domaine `rdv-test.owavi.com` :

```bash
sudo yunohost app install https://github.com/pandor789/easyappointments/tree/yunohost-lab \
  -a "domain=rdv-test.owavi.com&init_main_permission=admins&language=french"
```

Terminer l'assistant dans le navigateur à l'adresse choisie. Créer un administrateur
distinct. L'assistant applique les migrations d'Easy!Appointments (y compris les
migrations 070–072) à la base neuve. Ne pas lancer `console install` ou `console migrate fresh` sur une base existante.

Vérifier l'isolation (lecture seule) :

```bash
sudo yunohost app info easyappointments
sudo yunohost app info easyappointments-lab
sudo systemctl status easyappointments-lab-sync.timer easyappointments-lab-notifications.timer --no-pager
```

La commande systemctl status peut renvoyer un code non nul si les unités sont
inactives, ce qui est attendu à ce stade.

## Activer les tâches de test

Créer sur Baïkal un compte et un calendrier dédiés uniquement à ce LAB ; ne jamais
renseigner l'URL ou les identifiants d'un calendrier réel. Configurer le connecteur
depuis le LAB (Google désactivé). Si le serveur est résolu en IP privée, consulter
les règles de sécurité du fork ; ne pas désactiver la protection SSRF.

Configurer un récepteur SMTP de test isolé dans `/var/www/easyappointments-lab/application/config/email.php`
avant activation de la notification ; uniquement des destinataires fictifs/contrôlés.
Le réglage initial `mail.invalid` empêche l'envoi normal vers Internet. Un échec SMTP
peut laisser un travail de notification incertain, à traiter manuellement.

Puis, et seulement après ces vérifications :

```bash
sudo touch /etc/yunohost/apps/easyappointments-lab/workers-approved
sudo systemctl enable --now easyappointments-lab-sync.timer easyappointments-lab-notifications.timer
sudo systemctl list-timers 'easyappointments-lab-*' --all --no-pager
```

Sync chaque minute, notifications toutes les 15 secondes (délai minimum de 30 s
après vérification, relecture avant envoi ; les conflits/pannes prolongent ce délai).
Logs :

```bash
sudo journalctl -u easyappointments-lab-sync.service -u easyappointments-lab-notifications.service -n 50 --no-pager
```

Suspendre uniquement le LAB :

```bash
sudo systemctl disable --now easyappointments-lab-sync.timer easyappointments-lab-notifications.timer
sudo systemctl stop easyappointments-lab-sync.service easyappointments-lab-notifications.service
sudo rm -f /etc/yunohost/apps/easyappointments-lab/workers-approved
```

L'upgrade, le changement d'URL et la restauration suspendent les tâches : les
réapprouver seulement après vérification. Pour retirer le LAB (efface uniquement ses
données), utiliser explicitement `sudo yunohost app remove easyappointments-lab` ;
ne jamais utiliser cette commande avec l'ID de production.

## Validation et limites

Le paquet utilise les helpers du paquet officiel, un identifiant unique, des
garde-fous dans les scripts et des templates systemd au nom de l'instance. Les
ressources (base, utilisateur, appdir, PHP-FPM, Nginx) sont gérées par YunoHost ;
l'ajout d'une application peut recharger les services partagés Nginx/PHP-FPM.
Le workflow vérifie les scripts et la configuration, les tests PHP 8.5, le ZIP
assemblé avec dépendances, et une installation applicative neuve dans une MariaDB
jetable. Ce n'est pas un test de déploiement YunoHost complet. Sur le serveur réel,
vérifier le DNS, le certificat, les permissions, le parcours navigateur, le SMTP et
Baïkal. Ne pas ouvrir le LAB aux visiteurs tant que les tests internes ne sont pas
terminés. Aucune migration de données réelles n'est prévue.

### Validation du ZIP publié

[Exécution GitHub Actions 50699430652](https://github.com/pandor789/easyappointments/actions/runs/50699430652) :
contrôles d'isolation réussis ; PHP 8.5.14, 130 tests / 191 assertions sans échec,
avec 7 dépréciations signalées ; frontend compilé ; installation applicative
neuve et tables de migration vérifiées sur MariaDB 10.11 ; commandes des deux
workers exécutées sur la base de test. Publication réussie.
Le checksum du manifeste correspond au SHA-256 calculé en CI et au digest
de l'asset publié sur GitHub. Les 7 dépréciations PHP 8.5 restent à analyser.
