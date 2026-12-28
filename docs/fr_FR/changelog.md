# Changelog Luna

# Changelog plugin luna

>**IMPORTANT**
>
>Pour rappel s'il n'y a pas d'information sur la mise à jour, c'est que celle-ci concerne uniquement de la mise à jour de documentation, de traduction ou de texte.

# 28/12/2026

- WiFi : la connexion à un réseau choisi dans la liste fonctionne de nouveau. Depuis la version du 17/12/2026, le libellé affiché (signal, canal, sécurité) était enregistré à la place du nom du réseau et la Luna ne se connectait pas. Sur la Luna d'usine, le nom enregistré est corrigé à la mise à jour du plugin. Il faut ensuite sauvegarder de nouveau le WiFi.
- WiFi : la Luna d'usine se connecte désormais aux routeurs réglés en WPA2/WPA3, fréquents sur les box récentes. Le plugin créait un profil en WPA3 seul, qui ne se connectait jamais. Ces profils sont corrigés à la mise à jour du plugin lorsque le réseau est à portée.
- WiFi : les réglages du réseau (reconnexion sans limite d'essais, IP fixe, DNS) s'appliquent désormais au bon profil. Ils étaient ignorés lorsque NetworkManager avait nommé le profil « SSID 1 ». La mise à jour du plugin corrige la reconnexion des profils existants. Une IP fixe ou un DNS ignoré est à sauvegarder de nouveau dans l'onglet WiFi.

# 24/12/2026

- WiFi : lorsque le pilote de la puce se bloque (erreurs `rtl8821c_power_on` en boucle dans les journaux, aucune connexion possible), il est rechargé automatiquement, sans redémarrer la box. Trois essais au maximum par 24 heures, puis un message invite à redémarrer. Si la box redémarre pendant un essai, les suivants sont suspendus tant qu'elle n'est pas restée allumée 24 heures. Un WiFi connecté ou un hotspot actif n'est jamais interrompu.
- Rotation des logs (onglet Avancé) : la rotation est désormais vérifiée toutes les heures. Elle ne l'était qu'une fois par jour, ce qui laissait le temps aux logs de remplir le disque. La durée et le nombre d'archives du profil s'appliquent aussi aux logs système. Le profil « Lourd » est limité à 1 Go par fichier. À l'installation et à chaque mise à jour du plugin, le profil choisi est réappliqué. Si aucun ne l'a été, le profil « Léger » est activé.

# 17/12/2026

- WiFi : le réseau enregistré est de nouveau affiché au chargement de la page. S'il n'est pas détecté lors d'un scan, il reste sélectionné avec la mention « Non détecté lors du scan » au lieu d'être remplacé par le premier réseau de la liste. La sauvegarde est refusée si aucun réseau n'est sélectionné ([#48](https://github.com/jeedom/plugin-luna/issues/48)).
- Correction des avertissements PHP 7.4 lors de la vérification de la carte micro-SD et de l’affichage des priorités réseau.
- La liste des connexions indique l'interface utilisée par NetworkManager, y compris pour la 4G.
- Le modem LTE démarre de nouveau avec la box après une mise à jour du plugin ou un démarrage manuel. Les Luna détectées sans modem conservent le service désactivé.
- Le service `jeedomLTE` vérifie trois fois l’absence du modem ou de la SIM avant de couper l’alimentation. Une erreur de communication avec ModemManager ne déclenche plus de redémarrage. Le journal indique l’heure et le motif de chaque tentative.
- La 4G négocie automatiquement IPv4 et IPv6. Une seule des deux familles suffit pour se connecter. L’APN peut rester vide pour utiliser celui de l’abonnement. La coche reconnaît aussi les adresses IPv6 globales.
- La supervision teste les deux familles IP sur les deux images de la Luna. Un accès prioritaire limité à IPv4 évite désormais de consommer le forfait 4G pour le trafic IPv6 courant, même sans supervision.
- L’ordre des connexions sauvegardé dans l’onglet Général s’applique aux routes IPv4 et IPv6.
- Les mises à jour du plugin préservent la connexion 4G si les fichiers du service LTE sont inchangés. L’onglet LTE suit automatiquement l’initialisation du modem.
- L’onglet Général affiche les métriques réelles des routes IPv4 et IPv6. La valeur automatique `-1` ne place plus la 4G en tête. Sauvegarder l’équipement sans changer l’ordre conserve les priorités réseau.
- Le profil JeedomLTE autorise les routes par défaut IPv4 et IPv6 sans modifier les priorités réseau. La correction prend effet à la prochaine connexion 4G.

# 16/12/2026

- Retrait de la gestion des correctifs automatiques Debian du plugin. Le réglage et les alertes passent dans le Core Jeedom, onglet OS/DB.

# 14/12/2026

- L'onglet LTE est toujours affiché. Tant qu'aucun module n'a été détecté, il propose un bouton *Détecter le module LTE* qui relance la détection (jusqu'à 6 minutes) et en suit l'avancement
- À l'ouverture du plugin, une détection qui n'aboutit pas affiche un avertissement au lieu de laisser l'écran de chargement indéfiniment
- Installation et mise à jour : la présence du module LTE n'est plus forcée à « absent » tant que la détection n'a pas conclu
- Image Debian 13 : une Luna dont la détection est en cours n'est plus considérée comme équipée d'un module LTE
- Le fichier du service `jeedomLTE` est mis à jour à chaque mise à jour du plugin ; le service n'est réactivé que si aucune détection n'a conclu

# 10/12/2026

- Image Debian 13 : nouvelle bascule Internet. NetworkManager gère seul la perte de lien ; le script ne fait plus qu'abaisser à chaud la priorité d'un Ethernet ou d'un Wi-Fi sans Internet (3 cibles testées), sans relancer les connexions ni toucher à la 4G, et tout est rétabli à l'arrêt du service. Les pénalités enregistrées par l'ancienne version sont retirées
- Image Debian 13 : la box reste joignable depuis les autres sous-réseaux du LAN quand la 4G porte Internet (routage par source, si le noyau le permet)
- Activation de la bascule : la vérification de connectivité de NetworkManager est désactivée par un fichier dédié, et le service démarre après NetworkManager
- `jeedomLTE` relance le modem (2 fois au plus par démarrage) quand la SIM n'a pas été lue
- Profil `JeedomLTE` : APN, identifiant, mot de passe et code PIN sont échappés ; sur l'image Debian 13, le bearer d'attachement utilise l'APN configuré
- Onglet 4G : l'indicateur « Connexion LTE » reconnaît l'interface QMI de l'image Debian 13, et le déblocage SIM n'affiche plus `sim-pin2`

# 07/12/2026

- Prise en charge de la nouvelle image Debian 13 de la Luna (native) : batterie, anneau lumineux, carte micro-SD, Ethernet (`end0`), LoRa (relais `luna-lora` de l'image) et 4G
- Sur cette image, le plugin ne modifie plus le système (pas de patch, ni de `/etc/hosts`, ni de sources APT) et masque la restauration d'usine, remplacée par le flash USB
- L'anneau lumineux propose le mode *Automatique (batterie)* sur cette image
- Le script de failover détecte le port Ethernet de l'image Debian 13
- Image Debian 13 : le failover suit l'interface 4G de NetworkManager (QMI) au lieu de `ppp0`, qui n'y existe pas
- Les SMS utilisent le modem présent, quel que soit son numéro dans ModemManager après une relance du modem
- `jeedomLTE` attend jusqu'à 60 s que le modem apparaisse au démarrage avant de le redémarrer, et ses fichiers sont mis à jour avec le plugin
- Image Debian 13 : l'onglet LoRa reste affiché quand la détection du concentrateur échoue, avec un bouton pour la relancer

# 21/09/2026

- Correction des sources Debian pour l'installation des dépendances de plugins
- Suppression de l'appel à un fichier Javascript inexistant

# 05/04/2026

- Ajout d'une commande *Température CPU*
- Modification du type de la commande *Température Batterie* en *Numérique* au lieu de *Autre*
- Correction sur les paramètres d'affichage des commandes action pour la batterie
- Correction sur la gestion des profiles wifi lors de la config lte
- Ajout du changement du swap disponible via l'onget Avancé
- Ajout du lancement du LTE via le bouton *Relancer configuration du Plugin*
- Ajout de la gestion du kernel panic après l'installation ou la mise à jour du plugin Luna
- Ajout du bouton "Reconfigurer le packet forwarder" dans la partie Lora
- Ajout de l'onglet Avancé afin de pouvoir changer le mot de passe root SSH, configuration la rotation des logs, activer/désactiver le “factory reset” par bouton, activer/désactiver le script de failover réseau et planifier un redémarrage automatique de la box
- Mise en place une configuration pour limiter l'espace disque utilisé par les journaux, en ajustant les paramètres de rotation et de rétention.
- Ajout Outils Administration
- Mise en place d'un service LTE pour reconnecter le modem
- Reprise de l'UI sur la partie LTE
- Ajout de plusieurs paramètres pour l'auto connecte des connexions wifi et hotspot (il faut supprimer la connexion wifi et la recréer)
- Optimisation UI priorites des connexions
- Activation de la batterie a la mise a jour et installation du plugin
- Correction Syntaxe sur l'onglet Batterie pour plus de précision
- Ajout d'un templateWidget sur la tuile du dashboard

# 02/05/2024

- Ajout des commandes pour allumer et éteindre la batterie

# 05/02/2024

- Correction double Ip
- Ajout des inforamtions APN pour une meilleur connexion 4G

# 19/12/2023

- correction de l'erreur (The stream or file "/var/www/html/core/class/../../log/" could not be opened in append mode: failed to open stream: Is a directory)

# 07/12/2023

- Nouveau module pour le hotspot avec dhcp.

# 18/11/2023

- Divers correctifs et améliorations du code

# 29/10/2023

- Fix batterie status.

# 20/10/2023

- Ajout LiXee-GSM dans les regles usb (debrancher puis rebrancher l'equipement pour le voir avec la nouvelle laision usb)

# 14/09/2023

- Nouvelle interface pour le plugin mobile.
- Hotspot
- 2 wifis disponibles.
- LTE avec prise en charge du plugin sms
- Nouveau formatage de la carte SD
- Priorisation des connexion.
- Fixer une adresse ip (Wifi et Ethernet)

# 06/09/2023

- Changement du scenario du bouton Alimentation a l'arriere de la box. (voir documentation)
- Mise à jour LTE pour erreur de demande LTE alors que box non compatible.

# 02/05/2023

- Patch LocalHost (changement des droits).
- Patch done fonction (clignotement de la led verte de la box résolu).
- Ajout de la fonction LTE pour les boxs avec option LTE.
- Ajout de la fonction LORA pour les box avec option LORA.
- Ajout des usb Fixe (ttyUSBLUNA-Zigbee a utiliser dnas le plugin Zigbee pour ne plus avoir de souci d'usb qui change.)

# 27/03/2023

- Nouvelle image Luna
- Patch Localhost
- Patch Batterie
- Patch USB fixed (LORA-zigbee fixed)

# 21/02/2023

- Partitionnage SD.
- Activation Lora pour les Luna avec Lora integré (Pro).
- Fix souci de Localhost sur la box.

# 19/11/2022

- SD (gestion)
- Fix Batterie Luna (gestion de l'arrêt de Linux ainsi que de la batterie dans le systeme).
- Corrections orthographiques (merci FuraxWorld)

# 3/11/2022

Ajout des nouveautés :

- Wifi connexion
- Led (gestion)
- Batterie (gestion)

# 20/10/2022

- Debut du plugin
