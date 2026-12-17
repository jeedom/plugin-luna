# Plugin Luna

# depuis le 27/03/2023 nouvelle image Jeedom Luna (dit V2)

Vous pouvez faire une maj sans perte de backup etc en cliquant sur "Mise à jour du module de Recovery". cela redémarrera votre Jeedom Luna mais vous ne perdrez pas vos configurations. Cela fera des changements dans le module de recovery et de boot de la box ce qui permettra une meilleure stabilité de celle-ci.

# Attention souci de Flashage des Luna

Nous avons eu un retour sur une erreur de flashage de certaines boxs Jeedom Luna. (uniquement celles expédiées avant 2023)
Nous sommes désolé pour ceci et avons prévenu notre revendeur Domadoo.

Si vous arrivez à vous connecter à votre Jeedom, merci de lancer le plugin Luna (Plugins/Passerelle domotique/luna) et d'aller dans :

- Mise à jour du module de Recovery
Puis faire le recovery dans :
- Recovery (Reset Factory)
Cela mettra a jour votre Box complètement.

Si vous n'avez pas d'accès à votre box, merci de laisser appuyé le bouton reset de la box pendant plus de 10 secondes; au relâchement de ce dernier, la box devrait clignoter.
Laissez-la finir le processus. Jeedom devrait redevenir opérationnel. Vous pourrez faire la procedure ci-dessus pour une mise à jour complète.

Si elle ne clignote pas :

- Veuillez contacter Domadoo via le lien suivant; l'équipe Domadoo vous fournira une étiquette de retour et vous réexpédiera une Luna correctement flashée :
<https://www.domadoo.fr/rma>

# Image Debian 13 (Jeedom natif)

Sur une Luna flashée avec l'image Debian 13 « Jeedom natif », le plugin est préinstallé.
Il détecte cette image et pilote le matériel avec les outils qu'elle fournit.

- **Batterie et anneau** : commandes de l'image (`/usr/libexec/luna-control`). L'anneau propose en plus le mode *Automatique (batterie)*.
- **Carte micro-SD** : insérer une carte déjà formatée en ext4. Les sauvegardes vont dans `/mnt/lunasd/jeedom-backup`. Le partitionnement depuis le plugin n'est pas disponible.
- **LoRa** : le packet forwarder est fourni par l'image (service `luna-lora`). L'onglet affiche son état et l'EUI de la passerelle, repris automatiquement par le plugin LNS. Si aucun concentrateur n'est détecté, l'onglet propose de relancer la détection ; le détail est dans `journalctl -u luna-lora.service`.
- **4G** : le plugin installe le service `jeedomLTE`, qui alimente le modem comme sur l'ancien système.
- **Restore** et **Factory reset par bouton** ne sont pas disponibles : la Luna se réinstalle par flash USB.

## Mises à jour de sécurité

La gestion des correctifs automatiques de Debian passe dans le Core Jeedom, sous **Réglages → Système → Configuration → OS/DB**. Le plugin ne les active plus lors de l’installation de ses dépendances. Les réglages APT déjà en place sont conservés.

# Les fonctionnalités du plugin Luna

> USB Fix

Dans la version du plugin Luna du 02/05/2023, le port Zigbee a été fixé, vous devez utiliser le port ttyUSBLUNA-Zigbee.
Pour les usb externes, cela ce fixe aussi automatiquement avec le nom et ou numero de série.

> Mise à jour du module de Recovery

La mise à jour permet de mettre la dernière image en place sur la Luna; celle-ci utilisera cette image lors d’un recovery (bouton reset de la box ou bouton recovery sur le plugin).
Cliquer sur le bouton recovery; la Luna téléchargera la dernière version de son image et redémarrera, les leds vertes sur le boîtier de la Luna vont clignoter.
Une fois ces dernières fixes, vous pourrez y accéder de nouveau via son adresse IP ou via <http://jeedomluna.local>; le logiciel de recovery sera à jour.

> Recovery (Reset Factory)

Lors d’un reset factory la box est rétablie en configuration d’usine selon l’image mise a jour via le bouton donné ci-dessus.
ATTENTION : Il faut faire un backup de votre box avant cette opération car vous allez perdre les données de votre box (excepté le backup sur la carte SD).

> LED

Vous pouvez via la commande de type select changer la couleur et l’animation de la led (peut être éteinte).

> Batterie

La batterie est activée à l'installation/mise à jour du plugin: vous pouvez si vous le souhaitez la désactiver en cliquant sur la commande Eteindre la batterie
Vous pouvez, via deux retours d’informations, avoir le pourcentage de batterie ainsi que le type d’alimentation de votre box. (`Charging`, `Discharging`, `Full` etc).

> SD

Permet la gestion (formatage) de la carte micro-SD que vous pouvez ajouter à la box, ainsi que le transfert vers cette carte SD des backups Jeedom.

> Les boutons Alimentation et Reset (v1) Plugin Luna pas à jour

- Reset : moins de 1 seconde pour un reboot forcé de la box.
- Reset : plus de 10 secondes pour un Reset Factory de la box.
- Alimentation : plus de 10 secondes pour un arrêt de la fox forcé avec arrêt de la batterie (il faut préalablement enlever l'alimentation électrique pour le faire).

> Les boutons Alimentation et Reset (v2 nouvelle image)

- Bouton Reset : moins de 1 seconde pour un redémarrage materiel de la box Luna.

- Bouton Alimentation : entre 1 et 4 secondes pour un arrêt ou allumage de la batterie (Orange = éteint, Vert = Allumé).
- Bouton Alimentation : entre 5 et 9 secondes redémarrage de la box (clignotement bleu au relâchement).
- Bouton Alimentation : entre 10 et 20 secondes pour un arrêt de la box (clignotement orange au relâchement).
- Bouton Alimentation : plus de 30 secondes pour Reset Factory de la box (clignotement rouge au relâchement).

> Lora (uniquement pour les boxs Jeedom Luna vendues avec le module Lora de Jeedom)

- Détection automatique du module et lancement du packet forwarder, sur le localhost de la Jeedom. Utiliser le plugin LNS pour installation de l'applicatif; rien est à faire depuis le plugin Luna, tout est automatique.
- possibilité de le désactiver dans la partie LTE

> Hotspot

Dans la partie WiFi du plugin, vous pouvez cocher la case "Hotspot", ce qui vous permettra de créer un point d'accès WiFi sur votre Box Luna. Vous pouvez activer le mode DHCP, qui attribuera automatiquement une adresse IP aux clients qui se connectent à votre Box via le point d'accès. Pour la partie adresse IP du DHCP, voici un exemple : si vous choisissez 192.168.4.1, les adresses IP de votre serveur DHCP seront, selon le masque de sous-réseau (255.255.255.0), dans la plage allant de 192.168.4.2 à 192.168.4.254.

> Fixer une IP

- vous pouvez dans la page Ethernet ou wifi du plugin luna fixer les adresses ip de celle-ci, pour fixer l'Ethernet vous devez au préalable avoir une connexion wifi activer.

> Prioriser les connexions

L’onglet **Général** affiche les métriques des routes par défaut au chargement de la page, y compris quand NetworkManager les attribue automatiquement. Pour chaque protocole, la valeur la plus basse est prioritaire. Un tiret indique qu’aucune route par défaut n’a été trouvée pour ce protocole.

Le tableau trie d’abord les connexions selon le protocole disponible sur le plus grand nombre d’entre elles, avec une préférence pour IPv4 en cas d’égalité. L’autre protocole départage les connexions de même métrique. Les deux colonnes permettent de repérer des priorités différentes en IPv4 et en IPv6.

Pour modifier les priorités, faites glisser les lignes dans l’ordre souhaité. La case **Appliquer cet ordre à IPv4 et IPv6** se coche automatiquement. Vous pouvez aussi la cocher pour appliquer l’ordre affiché aux deux protocoles. Enregistrez avec **Sauvegarder**. Cette opération réactive les connexions et peut interrompre brièvement un accès à distance. Si la case reste décochée, la sauvegarde de l’équipement conserve les réglages réseau.

Si l’accès prioritaire fournit uniquement une route IPv4, la box évite de passer par la 4G pour son trafic IPv6 courant. Cette protection reste active quand la supervision est désactivée. Si vous placez la 4G en tête, elle peut utiliser les deux protocoles.

La supervision Internet de l’onglet **Avancé** teste les accès Ethernet et Wi-Fi par ping en IPv4 et, si nécessaire, en IPv6. Une réponse dans une seule famille suffit. En cas d’échec, la priorité de l’accès est abaissée temporairement. La 4G est testée uniquement si aucun accès principal ne répond. Sans supervision, la box se fie aux routes disponibles et ne détecte pas une panne Internet derrière un routeur encore connecté.

> Le plugin luna vous permet de vous connecter depuis votre luna à un réseau Wifi (avec ou sans mot de passe).

Pour ce faire, aller dans le plugin luna, puis sélectionner l’équipement Luna. A cet endroit vous pouvez activer puis sélectionner le wifi que vous souhaitez (2.4Ghz et 5Ghz), puis taper le mot de passe et sauvegarder.

> 4G (uniquement compatible avec les boxs Jeedom Luna 4G)

Dans l’onglet **LTE**, lancez au besoin **Détecter le module LTE**, puis renseignez le code PIN si la carte SIM est verrouillée. Activez les données cellulaires. La Luna demande automatiquement IPv4 et IPv6. Elle peut se connecter si l’opérateur ne fournit que l’une des deux.

La mise à jour applique ce réglage au profil JeedomLTE existant pour sa prochaine connexion. Pour l’appliquer immédiatement, sauvegardez la configuration LTE. Cette action relance la connexion mobile.

Renseignez l’APN et les identifiants fournis par l’opérateur. Si l’abonnement fournit un APN par défaut, vous pouvez laisser le champ **APN** vide. Cliquez sur **Sauvegarder la configuration LTE**.

La coche verte indique que l’interface 4G possède une IPv4 ou une IPv6 globale. Elle ne vérifie pas l’accès à Internet. Sur un accès uniquement IPv6, la disponibilité des services exclusivement IPv4 dépend des mécanismes de traduction disponibles.

/!\ Attention Le plugin SMS ne fonctionne pas en même temps que la 4G sur la Luna 4G. /!\

> Onglet Avancé

L'onglet avancé est à manipuler avec précaution.

Il permet :
 - de modifier le mot de passe root
 - de changer la conservation des logs système afin de réduire l'espace utilisé par les logs
 - activer / désactiver le factory reset via l'appui long sur le bouton (+ de 30 secondes)
 - activer / désactiver la supervision de la connectivité internet afin de prioriser l'ordre suivant : Ethernet -> Wifi -> LTE
 - programmer le redémarrage de la box (de façon unique ou récurrente)

# FAQ

>**Je possede une Luna 4G, mais l'onglet LTE ne s'affiche pas**
>
>Dans l'onglet Général, il y a des Options d'administration. Cliquez sur Relancer configuration du Plugin

![adminTools](../images/adminTools.png)


