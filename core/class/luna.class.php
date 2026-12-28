<?php

/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Jeedom is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
 */

/* * ***************************Includes********************************* */
require_once __DIR__  . '/../../../../core/php/core.inc.php';

class luna extends eqLogic {
  /*     * *************************Attributs****************************** */

  /* ----- IMAGE NATIVE (Debian 13) ----- */
  // The Debian 13 native image ships this hardware helper. Its presence selects
  // the code paths below, the factory Luna system keeps the historical ones.
  const NATIVE_CONTROL = '/usr/libexec/luna-control';
  const NATIVE_SD = '/dev/lunabackupsd';
  const NATIVE_SD_MOUNT = '/mnt/lunasd';
  const NATIVE_SD_BACKUP = '/mnt/lunasd/jeedom-backup';
  const NATIVE_LORA_EUI = '/var/lib/luna-lora/gateway-eui';
  const NATIVE_LORA_SERVICE = 'luna-lora.service';
  private static $_nativeStatus = null;

  public static function isNativeImage() {
    return is_executable(self::NATIVE_CONTROL);
  }

  public static function nativeControl($_action, $_settings = array()) {
    $process = proc_open(
      array('sudo', '-n', '--', self::NATIVE_CONTROL, $_action),
      array(array('pipe', 'r'), array('pipe', 'w'), array('redirect', 1)),
      $pipes
    );
    if (!is_resource($process)) {
      throw new Exception(__('Impossible de lancer la commande Luna', __FILE__));
    }
    fwrite($pipes[0], json_encode((object) $_settings));
    fclose($pipes[0]);
    $output = trim(stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    if (proc_close($process) !== 0) {
      throw new Exception($output != '' ? $output : __('La commande Luna a échoué', __FILE__));
    }
    if ($_action != 'status') {
      self::$_nativeStatus = null;
    }
    return $output;
  }

  public static function nativeStatus($_key = null, $_default = null) {
    if (self::$_nativeStatus === null) {
      try {
        self::$_nativeStatus = json_decode(self::nativeControl('status'), true) ?: array();
      } catch (Exception $e) {
        log::add(__CLASS__, 'error', __('Lecture de l\'état de la Luna impossible', __FILE__) . ' : ' . $e->getMessage());
        return $_default;
      }
    }
    if ($_key === null) {
      return self::$_nativeStatus;
    }
    return isset(self::$_nativeStatus[$_key]) ? self::$_nativeStatus[$_key] : $_default;
  }

  public static function notOnNativeImage() {
    if (self::isNativeImage()) {
      throw new Exception(__('Fonction indisponible sur l\'image Debian 13 de la Luna. Pour réinstaller la box, la reflasher par USB.', __FILE__));
    }
  }

  // NetworkManager profile of the wired port: "Wired connection 1" on the
  // factory system, the image's own profile on Debian 13.
  public static function ethernetConnection() {
    if (self::isNativeImage()) {
      foreach (explode("\n", (string) shell_exec('sudo nmcli -t -f NAME,TYPE con show')) as $line) {
        $line = str_replace('\\:', "\0", trim($line));
        $parts = explode(':', $line);
        if (count($parts) == 2 && $parts[1] == '802-3-ethernet') {
          return str_replace("\0", ':', $parts[0]);
        }
      }
    }
    return 'Wired connection 1';
  }

  public static function installNative($_type) {
    log::add(__CLASS__, 'info', __('Image Debian 13 détectée : configuration système gérée par l\'image', __FILE__));
    self::installJeedomLTE();
    self::startJeedomLTE(true);
    self::installFailover();
    luna::installLora();
    luna::checkLunaLte(false);
  }
  /* ----- FIN IMAGE NATIVE ----- */

  public static function dependancy_info() {
    $return = array();
    $return['progress_file'] = jeedom::getTmpFolder(__CLASS__) . '/dependance';
    $return['state'] = 'ok';
    log::add(__CLASS__, 'debug', 'sys > ' . system::getCmdSudo() . system::get('cmd_check') . '-E "rsync|cloud\-guest\-utils" | wc -l');
    if (exec(system::getCmdSudo() . system::get('cmd_check') . '-E "rsync|cloud\-guest\-utils" | wc -l') < 4) {
      $return['state'] = 'nok';
    }
    return $return;
  }

  public static function dependancy_install() {
    log::add(__CLASS__, 'error', __('Lancement de l\'installation des dépendances Luna', __FILE__));
    log::remove(__CLASS__ . '_update');
    plugin::byId('luna')->callInstallFunction('install');
    return array('script' => __DIR__ . '/../../resources/install_#stype#.sh ' . jeedom::getTmpFolder(__CLASS__) . '/dependance', 'log' => log::getPathToLog(__CLASS__ . '_update'));
  }

  /*     * ***********************Methode static*************************** */

  /* ----- RECOVERY et MIGRATION ----- */
  public static function put_ini_file($file, $array, $i = 0) {
    $str = "[core]\n";
    foreach ($array as $k => $v) {
      if (is_array($v)) {
        $str .= str_repeat(" ", $i * 2) . "[$k]" . PHP_EOL;
        $str .= self::put_ini_file("", $v, $i + 1);
      } else
        $str .= str_repeat(" ", $i * 2) . "$k = $v" . PHP_EOL;
    }
    if ($file)
      return file_put_contents($file, $str);
    else
      return $str;
  }

  public static function startMigration() {
    self::notOnNativeImage();
    log::clear('migrate');
    log::clear('downloadImage');
    config::save('migrationText', '{{prelancement}}');
    config::save('migration', 0);
    config::save('migrationTextfine', __('Détection en cours...', __FILE__));
    sleep(5);
    config::save('migrationText', 'emmc');
    config::save('migrationTextfine', __("Démarrage du test de l'image", __FILE__));
    if (luna::ddImg()) {
      config::save('migrationText', 'endMaj');
      return 'ok';
    }
  }

  public static function ddImg() {
    log::add(__CLASS__, 'debug', 'IN CREATE LOG');
    config::save('migrationText', 'verifdd');
    shell_exec('sudo mount /dev/mmcblk1p9 /userdata');
    if (luna::downloadImage()) {
      sleep(3);
      config::save('migrationText', 'dd');
      config::save('migrationTextfine', __('Image validée avec succes', __FILE__));
      sleep(3);
      return true;
    } else {
      log::add(__CLASS__, 'debug', 'ERREUR IMAGE MIGRATE');
      config::save('migrationText', 'errorDd');
      return false;
    }
  }

  public static function lancementRaZ() {
    self::notOnNativeImage();
    shell_exec('sudo fsreset');
    jeedom::rebootSystem();
  }

  public static function lancementMajRestauration() {
    self::notOnNativeImage();
    shell_exec('sudo mount /dev/mmcblk1p9 /userdata');
    shell_exec('sudo /usr/bin/updateEngine --image_url=/userdata/update.img --savepath=/userdata/update.img --misc=update --partition=0x3B00 --reboot');
  }

  public static function marketImg($text = true) {
    log::add(__CLASS__, 'debug', __('Demande d\'informations au Market.', __FILE__));
    if ($text == true) {
      config::save('migrationTextfine', __('Demande d\'informations au Market.', __FILE__));
      sleep(2);
    }
    if (class_exists('repo_market') && class_exists('marketClient', false)) {
      $urlArray = marketClient::request('GET', '/box-images/luna');
    } else {
      $jsonrpc = repo_market::getJsonRpc();
      if (!$jsonrpc->sendRequest('box::luna_image_url')) {
        throw new Exception($jsonrpc->getErrorMessage());
      }
      $urlArray = $jsonrpc->getResult();
    }
    if (!empty($urlArray['url']) && !empty($urlArray['SHA256']) && !empty($urlArray['size'])) {
      return $urlArray;
    }
    return false;
  }

  public static function downloadImage() {
    shell_exec('sudo mount /dev/mmcblk1p9 /userdata');
    $urlArray = luna::marketImg();
    if (!$urlArray) {
      log::add(__CLASS__, 'debug', __('Problème avec le Market.', __FILE__));
      return false;
    }
    $url = $urlArray['url'];
    $size = $urlArray['SHA256'];
    log::add(__CLASS__, 'debug', __('Téléchargement', __FILE__) . ' > ' . $size);
    exec('sudo pkill -9 wget');
    $path_imgOs = '/userdata';
    if (!file_exists($path_imgOs)) {
      mkdir($path_imgOs, 0644);
    }
    $find = false;
    $fichier = $path_imgOs . '/update.img';
    log::add(__CLASS__, 'debug', __('Fichier', __FILE__) . ' > ' . $fichier);
    if (file_exists($fichier)) {
      log::add(__CLASS__, 'debug', __('Test de l\'image (vérification SHA).', __FILE__));
      config::save('migrationTextfine', __('Test de l\'image (vérification SHA).', __FILE__));
      $sha_256 = hash_file('sha256', $fichier);
      log::add(__CLASS__, 'debug', __('Taille', __FILE__) . ' > ' . $size);
      log::add(__CLASS__, 'debug', __('SHA', __FILE__) . ' > ' . $sha_256);
      if ($size == $sha_256) {
        log::add(__CLASS__, 'debug', __('Image OK.', __FILE__));
        return true;
      } else {
        log::add(__CLASS__, 'debug', __('Image NOK.', __FILE__));
        config::save('migrationTextfine', __('Image NOK.', __FILE__));
        sleep(2);
        //RM fichier
        unlink($fichier);
      }
    }
    if ($find == false) {
      config::save('migrationText', 'upload');
      log::add(__CLASS__, 'debug', 'find a False');
      config::save('migrationTextfine', __('Téléchargement de l image depuis nos serveurs en cours...', __FILE__));
      log::add(__CLASS__, 'debug', 'URL > ' . $url);
      log::add(__CLASS__, 'debug', 'shell > sudo wget --progress=dot --dot=mega ' . $url . ' -a ' . log::getPathToLog('downloadImage') . ' -O ' . $path_imgOs . '/update.img >> ' . log::getPathToLog('downloadImage') . ' 2&>1');
      shell_exec('sudo wget --progress=dot --dot=mega ' . $url . ' -a ' . log::getPathToLog('downloadImage') . ' -O ' . $path_imgOs . '/update.img >> ' . log::getPathToLog('downloadImage'));
      sleep(10);
      $sha_256 = hash_file('sha256', $fichier);
      if ($size == $sha_256) {
        return true;
      } else {
        return false;
      }
    }
    return true;
  }

  public static function loopPercentage() {
    $urlArray = luna::marketImg(false);
    $size = $urlArray['size'];
    $GO = $size;
    $MO = $GO * 1024;
    $KO = $MO * 1024;
    $BytesGlobal = $KO * 1024;
    $level_percentage = 0;
    config::save('migration', $level_percentage);
    while (config::byKey('migration') < 100) {
      log::add(__CLASS__, 'debug', $level_percentage);
      sleep(1);
      $level_percentage = luna::percentageProgress($BytesGlobal);
      if (config::byKey('migration') < 101) {
        config::save('migration', $level_percentage);
      } else {
        log::add(__CLASS__, 'debug', 'NON save pour le 100%');
      }
    }
  }

  public static function percentageProgress($BytesGlobal) {
    $logMigrate = log::get('migrate', 0, 1);
    $logMigrateAll = log::get('migrate', 0, 10);

    $pos = self::posOut($logMigrateAll);
    $firstln = $logMigrate[0];
    log::add(__CLASS__, 'debug', __('AVANCEMENT', __FILE__) . ' : ' . $firstln);

    if ($pos == false) {
      $valueByte = stristr($firstln, 'bytes', true);
      $pourcentage = round((100 * $valueByte) / $BytesGlobal, 2);
      log::add(__CLASS__, 'debug', __('ETAT', __FILE__) . ' : ' . $pourcentage . '%');
      log::clear('migrate');
      if ($valueByte == '' || $valueByte == null) {
      } else {
        return $pourcentage;
      }
    } else {
      log::add(__CLASS__, 'debug', __('FIN', __FILE__) . ' 100%');
      return 100;
    }
  }


  public static function posOut($needles) {
    foreach ($needles as $needle) {
      $rep = strpos($needle, 'records');
      if ($rep != false) {
        log::add(__CLASS__, 'debug', __('Fin de migration.', __FILE__));
        return true;
      }
    }
    return false;
  }

  /* ------ FIN RECOVERY et MIGRATION ------ */


  public static function cron5() {
    self::checkWifiDriver();
    self::refreshStatus();
  }

  /** Relevé seul, aussi appelé après chaque commande : ne doit jamais réparer le WiFi. */
  public static function refreshStatus() {
    $eqLogics = eqLogic::byType('luna');
    foreach ($eqLogics as $luna) {
      log::add(__CLASS__, 'debug', 'Pull Cron luna');
      if ($luna->getIsEnable() != 1) {
        continue;
      };
      $ssid = $luna->getConfiguration('wifi1Ssid', null);
      //$ssid2 = $luna->getConfiguration('wifi2Ssid', null);
      $luna->checkAndUpdateCmd('battery', luna::batteryPourcentage());
      $luna->checkAndUpdateCmd('status', luna::batteryStatusLuna());
      $luna->checkAndUpdateCmd('activationBattery', luna::activationBattery());
      $luna->checkAndUpdateCmd('tempBattery', luna::batteryTemp());
      $luna->checkAndUpdateCmd('tempCPU', luna::cpuTemp());
      $luna->checkAndUpdateCmd('ssid', $luna->getConfiguration('wifi1Ssid'));
      if ($ssid != null) {
        $luna->checkAndUpdateCmd('isconnect', luna::isWificonnected($ssid));
      } else {
        $luna->checkAndUpdateCmd('isconnect', false);
      }
      //$luna->checkAndUpdateCmd('ssid2', $luna->getConfiguration('wifi2Ssid'));
      // if ($ssid2 != null) {
      //   $luna->checkAndUpdateCmd('isconnect2', luna::isWificonnected($ssid2));
      // } else {
      //   $luna->checkAndUpdateCmd('isconnect2', false);
      // }
      $luna->refreshWidget();
    }
    if (self::isNativeImage()) {
      luna::detectedLora();
    }
  }

  /* ----- START ----- */

  // public static function start() {
  //   log::add(__CLASS__, 'debug', __('Jeedom est démarré, vérification des connexions.', __FILE__));
  //   $luna = eqLogic::byLogicalId('wifi', __CLASS__);
  //   if (is_object($luna)) {
  //     if (luna::detectedLte() === true) {
  //       $TTYLTE = exec('sudo find /sys/devices/platform/ -name "ttyUSB*" | grep "2-1\.1\/" | grep "2-1\.1:1\.2" | grep -v "tty\/"');
  //       if ($TTYLTE == "") {
  //         luna::scanLTEModule();
  //       }
  //     }
  //   }
  // }

  /* ----- WIFI ----- */

  /**
   * Recharge le pilote WiFi de la Luna d'usine lorsqu'il plante en boucle.
   * Le script limite lui-même le nombre d'essais.
   */
  public static function checkWifiDriver() {
    if (self::isNativeImage()) {
      return;
    }
    $resultFile = '/run/luna-wifi-recovery/result';
    if (is_readable($resultFile)) {
      log::add(__CLASS__, 'info', trim((string) file_get_contents($resultFile)));
      shell_exec('sudo rm -f ' . $resultFile);
    }
    $script = escapeshellarg(realpath(__DIR__ . '/../../resources/wifi_recovery.sh'));
    exec('sudo /bin/bash ' . $script . ' check', $output, $status);
    if ($status === 10) {
      log::add(__CLASS__, 'warning', __('Pilote WiFi bloqué, rechargement en cours.', __FILE__));
      // Détaché : l'accès distant peut se couper. Le nom de l'unité interdit deux essais simultanés.
      exec('sudo systemd-run --collect --unit=luna-wifi-recovery /bin/bash ' . $script . ' repair 2>&1', $launch, $status);
      if ($status !== 0) {
        log::add(__CLASS__, 'warning', implode(' ', $launch));
      }
    } elseif ($status === 11) {
      message::add(__CLASS__, __('Le pilote WiFi de la Luna reste bloqué malgré plusieurs rechargements. Redémarrez la box.', __FILE__), '', 'wifiDriver');
    } elseif ($status === 12) {
      message::add(__CLASS__, __('La box a redémarré pendant un rechargement du pilote WiFi. Les rechargements automatiques sont suspendus pendant 24 heures. Redémarrez la box si le WiFi reste bloqué.', __FILE__), '', 'wifiDriver');
    } elseif ($status === 0) {
      message::removeByPluginLogicalId(__CLASS__, 'wifiDriver');
    }
  }

  public static function isWificonnected(string $ssid) {
    $safeSsid = escapeshellarg($ssid);
    $result = shell_exec("sudo nmcli d | grep -F -- {$safeSsid}");
    if (!is_string($result)) {
      return false;
    }
    log::add(__CLASS__, 'debug','Result : '. $result);
    if (strpos($result, 'connected') === false && strpos($result, 'connecté') === false) {
      return false;
    }
    return true;
  }

  public static function isWifiProfileexist(string $ssid, string $type = 'wifi') {
    $result = shell_exec("nmcli --fields NAME con show");
    if (!is_string($result)) {
      return false;
    }
    $countProfile = substr_count($result, $ssid);
    if ($countProfile > 1) {
      log::add(__CLASS__, 'debug', __('Suppression des profils.', __FILE__));
      $safeType = escapeshellarg($type);
      shell_exec("nmcli --pretty --fields UUID,TYPE con show | grep -F -- {$safeType} | awk '{print $1}' | while read line; do nmcli con delete uuid \$line; done");
      return true;
    } else if ($countProfile == 1) {
      return true;
    } else {
      return false;
    }
  }

  public static function deleteProfile(string $ssid) {
    $result = shell_exec("nmcli --fields NAME con show");
    $countProfile = substr_count($result, $ssid);
    if ($countProfile > 0) {
      log::add(__CLASS__, 'debug', __('Suppression des profils.', __FILE__));
      shell_exec("nmcli --pretty --fields UUID,TYPE con show | grep wifi | awk '{print $1}' | while read line; do nmcli con delete uuid  \$line; done");
      return true;
    } else {
      return false;
    }
  }

  public static function listWifi($forced = false, $interface = 1) {
    $interface = $interface - 1;
    log::add(__CLASS__, 'debug', 'Wifi enabled : ' . 'sudo nmcli -f SSID,SIGNAL,SECURITY,CHAN -t -m tabular dev wifi list ifname wlan' . $interface);
    $return = [];
    $scanresult = shell_exec('sudo nmcli -f SSID,SIGNAL,SECURITY,CHAN -t -m tabular dev wifi list ifname wlan' . $interface);
    $results = explode("\n", $scanresult);
    $return = array();
    foreach ($results as $result) {
      // log::add('luna', 'debug', 'Wifi scan : ' . $result);
      $result = str_replace('\:', '$%$%', $result);
      $wifiDetail = explode(':', $result);
      $chan = $wifiDetail[3];
      $security = $wifiDetail[2];
      if ($security == '') {
        $security = 'Aucune';
      }
      $signal =  $wifiDetail[1];
      $ssid = str_replace('$%$%', '\:', $wifiDetail[0]);
      if ($ssid != '') {
        if (isset($return[$ssid]) && $return[$ssid]['signal'] > $signal) {
          continue;
        }
        $return[$ssid] = array('ssid' => $ssid, 'signal' => $signal, 'security' => $security, 'channel' => $chan);
      }
    }
    return $return;
  }

  // escapeshellarg() supprime les caractères accentués quand PHP tourne en locale C.
  private static function shellQuote($_value) {
    return "'" . str_replace("'", "'\\''", (string) $_value) . "'";
  }

  /** Retire le libellé de la liste des réseaux, enregistré à la place du SSID par une version précédente. */
  public static function cleanSsid($_ssid) {
    return preg_replace('/ - (Signal : \d* Canal : \d* Sécurité - .*|Non détecté lors du scan)$/su', '', (string) $_ssid);
  }

  /**
   * Profils WiFi client d'un réseau : UUID => interface, actif, dernière connexion.
   */
  public static function wifiProfiles($_ssid) {
    $return = array();
    if (trim((string) $_ssid) === '') {
      return $return;
    }
    $nmcli = 'LC_ALL=C.UTF-8 nmcli --escape no ';
    $list = (string) shell_exec($nmcli . '-t -f UUID,TYPE,ACTIVE,TIMESTAMP con show');
    foreach (explode("\n", trim($list)) as $line) {
      $profile = explode(':', $line);
      if (count($profile) !== 4 || $profile[1] !== '802-11-wireless' || !preg_match('/^[0-9a-f-]{36}$/', $profile[0])) {
        continue;
      }
      $detail = explode("\n", (string) shell_exec($nmcli . '-g 802-11-wireless.ssid,802-11-wireless.mode,connection.interface-name con show uuid ' . $profile[0]));
      if ($detail[0] !== (string) $_ssid || (isset($detail[1]) && $detail[1] === 'ap')) {
        continue;
      }
      $return[$profile[0]] = array(
        'interface' => isset($detail[2]) ? $detail[2] : '',
        'active' => ($profile[2] === 'yes'),
        'timestamp' => (int) $profile[3]
      );
    }
    return $return;
  }

  /** Le profil actif d'abord, puis celui de l'interface, puis le dernier utilisé. */
  private static function wifiProfile($_ssid, $_interface) {
    $best = null;
    $bestRank = null;
    foreach (self::wifiProfiles($_ssid) as $uuid => $profile) {
      $rank = array($profile['active'], $profile['interface'] === $_interface, $profile['timestamp']);
      if ($bestRank === null || $rank > $bestRank) {
        $best = $uuid;
        $bestRank = $rank;
      }
    }
    return $best;
  }

  /** Reconnexion sans limite d'essais, par exemple après une coupure du routeur. */
  public static function keepWifiRetrying($_uuid) {
    shell_exec('sudo nmcli con modify uuid ' . $_uuid . ' connection.autoconnect-retries 0 connection.auth-retries 0 connection.multi-connect 3');
  }

  /**
   * Réseau mixte WPA2/WPA3 : NetworkManager y crée un profil WPA3 seul, que la
   * puce de la Luna d'usine ne sait pas utiliser (coupée juste après l'association).
   */
  private static function needsWpa2($_ssid) {
    if (self::isNativeImage()) {
      return false;
    }
    $wpa2 = false;
    $wpa3 = false;
    $scan = (string) shell_exec('sudo env LC_ALL=C.UTF-8 nmcli --escape no -t -f SECURITY,SSID dev wifi list');
    foreach (explode("\n", $scan) as $line) {
      $network = explode(':', $line, 2);
      if (count($network) !== 2 || $network[1] !== (string) $_ssid) {
        continue;
      }
      $security = explode(' ', $network[0]);
      // Un réseau d'entreprise (802.1X) n'utilise pas de clé partagée.
      if (in_array('802.1X', $security)) {
        return false;
      }
      $wpa2 = $wpa2 || in_array('WPA2', $security);
      $wpa3 = $wpa3 || in_array('WPA3', $security);
    }
    return $wpa2 && $wpa3;
  }

  private static function saveWpa2Profile($_ssid, $_password, $_interface) {
    $security = ' wifi-sec.key-mgmt wpa-psk wifi-sec.psk ' . self::shellQuote($_password);
    $uuid = self::wifiProfile($_ssid, $_interface);
    if ($uuid !== null) {
      shell_exec('sudo nmcli con modify uuid ' . $uuid . $security);
      return;
    }
    $ssid = self::shellQuote($_ssid);
    shell_exec('sudo nmcli con add type wifi con-name ' . $ssid . ' ifname ' . $_interface . ' ssid ' . $ssid . $security);
  }

  /** Repasse en WPA2 les profils WPA3 non connectés d'un réseau mixte. */
  public static function repairWpa3Profiles($_ssid) {
    $blocked = array();
    foreach (self::wifiProfiles($_ssid) as $uuid => $profile) {
      if (!$profile['active'] && trim((string) shell_exec('nmcli -g 802-11-wireless-security.key-mgmt con show uuid ' . $uuid)) === 'sae') {
        $blocked[] = $uuid;
      }
    }
    if (count($blocked) === 0 || !self::needsWpa2($_ssid)) {
      return;
    }
    foreach ($blocked as $uuid) {
      shell_exec('sudo nmcli con modify uuid ' . $uuid . ' wifi-sec.key-mgmt wpa-psk');
      log::add(__CLASS__, 'info', 'WiFi ' . $_ssid . ' : WPA3 -> WPA2');
    }
  }

  public static function saveWifi($data, $interface = 1) {
    $device = $interface - 1;
    log::add(__CLASS__, 'info', '┌──────────▶︎ :fg-success: Sauvegarde du WiFi :/fg: ◀︎───────────' . json_encode($data));
    $return = [];
    $stateWifi = $data[0]['configuration']['wifi' . $interface . 'Enabled'];
    $wifiMode = $data[0]['configuration']['wifi' . $interface . 'Mode'];
    $typeAdressage = $data[0]['configuration']['wifi' . $interface . 'TypeAdressage'];
    $wifiSsid = self::cleanSsid($data[0]['configuration']['wifi' . $interface . 'Ssid']);
    $wifiPassword = $data[0]['configuration']['wifi' . $interface . 'Password'];
    $wifiIp = $data[0]['configuration']['wifi' . $interface . 'ip'];
    $wifiMask = $data[0]['configuration']['wifi' . $interface . 'mask'];
    $wifiRouter = $data[0]['configuration']['wifi' . $interface . 'router'];
    $wifiDns = $data[0]['configuration']['wifi' . $interface . 'dns'];
    $wifiDnsOpt = $data[0]['configuration']['wifi' . $interface . 'dnsOpt'];
    $wifiHotspotName = $data[0]['configuration']['wifi' . $interface . 'hotspotname'];
    $wifiHotspotPwd = $data[0]['configuration']['wifi' . $interface . 'hotspotpwd'];
    $wifiHotspotdhcp = $data[0]['configuration']['wifi' . $interface . 'hotspotdhcp'];
    $wifiHotspotip = $data[0]['configuration']['wifi' . $interface . 'hotspotip'];
    $wifiHotspotmask = $data[0]['configuration']['wifi' . $interface . 'hotspotmask'];
    $wifiHotspotrouter = $data[0]['configuration']['wifi' . $interface . 'hotspotrouter'];
    $wifiHotspotdns = $data[0]['configuration']['wifi' . $interface . 'hotspotdns'];
    //log::add(__CLASS__, 'debug', 'save wifi >>sudo nmcli dev wlan'.$device.' connect '.$wifiSsid.' password '.$wifiPassword.''. json_encode($data[0]['configuration']));
    if ($stateWifi == 0) {
      shell_exec('sudo nmcli dev disconnect wlan' . $device);
      return;
    }
    if ($wifiMode == "client") {
      if (trim((string) $wifiSsid) === '') {
        throw new Exception(__('Aucun réseau WiFi sélectionné', __FILE__));
      }
      log::add(__CLASS__, 'debug', 'save wifi >> ' . $wifiSsid);
      if (self::needsWpa2($wifiSsid)) {
        self::saveWpa2Profile($wifiSsid, $wifiPassword, 'wlan' . $device);
      } else {
        shell_exec('sudo nmcli dev wifi connect ' . self::shellQuote($wifiSsid) . ' password ' . self::shellQuote($wifiPassword));
      }
      // NetworkManager peut nommer le profil « SSID 1 » : le retrouver par son SSID, jamais par son nom.
      $uuid = self::wifiProfile($wifiSsid, 'wlan' . $device);
      if ($uuid === null) {
        log::add(__CLASS__, 'error', __('Aucun profil WiFi trouvé pour le réseau :', __FILE__) . ' ' . $wifiSsid);
        return $return;
      }
      $modify = 'sudo nmcli con modify uuid ' . $uuid . ' ';
      //https://wiki.ubuntu.com/DebuggingNetworkManager/ReasonCodes
      shell_exec('sudo nmcli con down uuid ' . $uuid);
      shell_exec($modify . 'connection.interface-name wlan' . $device);
      if ($typeAdressage == 'dhcp') {
        shell_exec($modify . 'ipv4.method auto');
        if ($wifiDnsOpt != "") {
          shell_exec($modify . 'ipv4.ignore-auto-dns yes');
          shell_exec($modify . 'ipv4.dns ' . self::shellQuote($wifiDnsOpt));
        } else {
          shell_exec($modify . 'ipv4.ignore-auto-dns no');
        }
      } else {
        shell_exec($modify . 'ipv4.addresses ' . self::shellQuote(luna::convertIP($wifiIp, $wifiMask)) . ' ipv4.gateway ' . self::shellQuote($wifiRouter) . ' ipv4.dns ' . self::shellQuote($wifiDns) . ' ipv4.method manual');
      }
      shell_exec($modify . 'connection.autoconnect yes connection.autoconnect-priority 100');
      self::keepWifiRetrying($uuid);
      shell_exec('sudo nmcli con up uuid ' . $uuid);
      sleep(5);
    } else if ($wifiMode == "hotspot") {
      log::add(__CLASS__, 'info', '┌──────────▶︎ :fg-success: Sauvegarde du WiFi Hotspot:/fg: ◀︎───────────');
      self::cleanWifi($device);
      log::add(__CLASS__, 'debug', 'save wifi >>sudo nmcli device wifi hotspot ssid "' . $wifiHotspotName . '" password "' . $wifiHotspotPwd . '" ifname wlan' . $device . ' con-name Hotspot-wlan' . $device);
      shell_exec('sudo nmcli device wifi hotspot ssid "' . $wifiHotspotName . '" password "' . $wifiHotspotPwd . '" ifname wlan' . $device . ' con-name Hotspot-wlan' . $device);
      if ($wifiHotspotdhcp == true) {
        log::add(__CLASS__, 'debug', 'save wifi >> sudo nmcli con modify Hotspot-wlan' . $device . ' ipv4.addresses ' . luna::convertIP($wifiHotspotip, $wifiHotspotmask));
        shell_exec('sudo nmcli con modify Hotspot-wlan' . $device . ' ipv4.addresses ' . luna::convertIP($wifiHotspotip, $wifiHotspotmask));
      }
      shell_exec('sudo nmcli con modify Hotspot-wlan' . $device . ' connection.autoconnect yes');
      shell_exec('sudo nmcli con modify Hotspot-wlan' . $device . ' connection.autoconnect-priority 100');
      shell_exec('sudo nmcli con modify Hotspot-wlan' . $device . ' connection.autoconnect-retries 0');
      shell_exec('sudo nmcli con modify Hotspot-wlan' . $device . ' connection.multi-connect 3');
      shell_exec('sudo nmcli con modify Hotspot-wlan' . $device . ' connection.auth-retries 0');
      shell_exec('sudo nmcli con up Hotspot-wlan' . $device);
    }
    return $return;
  }

  public static function cleanWifi($device) {
    log::add(__CLASS__, 'info', '┌──────────▶︎ :fg-success: Clean Wifi :/fg: ◀︎───────────' . $device);
    shell_exec('sudo nmcli dev disconnect wlan' . $device);
    shell_exec('sudo nmcli con delete $(nmcli --fields UUID,TYPE con show | grep wifi | awk \'{print $1}\')');
    return;
  }

  public static function disconnectWifi($interface = 1) {
    $device = $interface - 1;
    shell_exec('sudo nmcli dev disconnect wlan' . $device);
    return;
  }

  public static function connectWifi($interface = 1) {
    $device = $interface - 1;
    shell_exec('sudo nmcli dev connect wlan' . $device);
    return;
  }

  public static function saveEthernet($data) {
    log::add(__CLASS__, 'info', '┌──────────▶︎ :fg-success: Sauvegarde Ethernet :/fg: ◀︎───────────' . json_encode($data));
    $return = [];
    $typeAdressage = $data[0]['configuration']['ethernetTypeAdressage'];
    $Ip = $data[0]['configuration']['ethernetip'];
    $Mask = $data[0]['configuration']['ethernetmask'];
    $Router = $data[0]['configuration']['ethernetrouter'];
    $Dns = $data[0]['configuration']['ethernetdns'];
    $DnsOpt = $data[0]['configuration']['ethernetdnsOpt'];

    log::add(__CLASS__, 'debug', 'save ethernet >>bbbb' . luna::convertIP($Ip, $Mask));
    $con = escapeshellarg(luna::ethernetConnection());
    if ($typeAdressage == 'dhcp') {
      shell_exec('sudo nmcli con modify ' . $con . ' ipv4.method auto');
      shell_exec('sudo nmcli con up ' . $con);
      if ($DnsOpt != "") {
        shell_exec('sudo nmcli con modify ' . $con . ' ipv4.ignore-auto-dns yes');
        shell_exec('sudo nmcli con modify ' . $con . ' ipv4.dns ' . $DnsOpt);
      } else {
        shell_exec('sudo nmcli con modify ' . $con . ' ipv4.ignore-auto-dns no');
      }
    } else {
      log::add(__CLASS__, 'debug', 'sudo nmcli con modify ' . $con . ' ipv4.addresses ' . luna::convertIP($Ip, $Mask) . ' ipv4.gateway ' . $Router . ' ipv4.dns ' . $Dns . ' ipv4.method manual');
      shell_exec('sudo nmcli con modify ' . $con . ' ipv4.addresses ' . luna::convertIP($Ip, $Mask) . ' ipv4.gateway ' . $Router . ' ipv4.dns ' . $Dns . ' ipv4.method manual');
      shell_exec('sudo nmcli con up ' . $con);
    }
    return $return;
  }

  // La valeur -1 du profil signifie « automatique ». Lire les routes réellement installées,
  // y compris une route IPv6 annoncée par le modem ou une pénalité temporaire de bascule.
  private static function defaultRouteMetrics($family) {
    $routes = json_decode((string) shell_exec('ip -j -' . $family . ' route show default'), true);
    $metrics = array();
    foreach ($routes ?? array() as $route) {
      if (($route['dst'] ?? '') !== 'default' || empty($route['dev']) || ($route['type'] ?? 'unicast') !== 'unicast') {
        continue;
      }
      if (in_array('linkdown', $route['flags'] ?? array(), true)) {
        continue;
      }
      $dev = $route['dev'];
      // ip omet le champ metric pour une route de métrique zéro.
      $metrics[$dev] = min($metrics[$dev] ?? PHP_INT_MAX, (int) ($route['metric'] ?? 0));
    }
    return $metrics;
  }

  public static function connectionPriorities() {
    $ipv4 = self::defaultRouteMetrics(4);
    $ipv6 = self::defaultRouteMetrics(6);
    $active = shell_exec('sudo nmcli -t --escape no -f UUID,TYPE,NAME con show --active');
    $connections = array();
    foreach (explode("\n", (string) $active) as $line) {
      // Le nom en dernière colonne peut lui-même contenir des deux-points.
      $fields = explode(':', rtrim($line, "\r"), 3);
      if (count($fields) !== 3 || in_array('', $fields, true)) {
        continue;
      }
      list($uuid, $type, $name) = $fields;
      if ($name === 'tun0' || $type === 'loopback') {
        continue;
      }
      // En 4G, DEVICE peut être le port de contrôle ttyUSB ou cdc-wdm.
      $iface = trim((string) shell_exec('sudo nmcli -g GENERAL.IP-IFACE con show uuid ' . escapeshellarg($uuid)));
      $connections[] = array(
        'uuid' => $uuid, 'type' => $type, 'name' => $name,
        'ipv4' => $ipv4[$iface] ?? null, 'ipv6' => $ipv6[$iface] ?? null
      );
    }

    // Comparer les métriques d'une même famille. Privilégier celle qui couvre le
    // plus de connexions, puis départager les ex æquo avec l'autre famille.
    $count4 = count(array_filter(array_column($connections, 'ipv4'), 'is_int'));
    $count6 = count(array_filter(array_column($connections, 'ipv6'), 'is_int'));
    $first = $count6 > $count4 ? 'ipv6' : 'ipv4';
    $second = $first === 'ipv4' ? 'ipv6' : 'ipv4';
    usort($connections, function ($a, $b) use ($first, $second) {
      return ($a[$first] ?? PHP_INT_MAX) <=> ($b[$first] ?? PHP_INT_MAX)
        ?: ($a[$second] ?? PHP_INT_MAX) <=> ($b[$second] ?? PHP_INT_MAX)
        ?: strcmp($a['name'], $b['name']);
    });
    return array('connections' => $connections, 'sort' => $first);
  }

  public static function savePriority($priorities) {
    log::add(__CLASS__, 'info', '┌──────────▶︎ :fg-success: Sauvegarde Priorités :/fg: ◀︎───────────' . json_encode($priorities));
    $prio = 1;
    foreach ($priorities as $priority) {
      $uuid = escapeshellarg($priority);
      $metric = $prio * 100;
      exec("sudo nmcli connection modify uuid $uuid ipv4.route-metric $metric ipv6.route-metric $metric", $output, $status);
      if ($status !== 0) {
        throw new Exception(__('Impossible de modifier la priorité réseau.', __FILE__));
      }
      shell_exec("sudo nmcli connection up uuid $uuid");
      $prio++;
    }
    return true;
  }

  public static function convertIP($ip, $mask) {
    return $ip . "/" . strlen(str_replace("0", "", decbin(ip2long($mask))));
  }


  public function createArrayWidgets() {
    $jsonTemplate = dirname(__FILE__) . '/../../data/widgetTemplate/widget.json';
    if (!file_exists($jsonTemplate)) {
      log::add(__CLASS__, 'info', '┌──────────▶︎ :fg-warning: Fichier de template non trouvé :/fg: ◀︎───────────');
      return;
    }
    $json = file_get_contents($jsonTemplate);
    $arrayCommands = array();
    $logicalsCmds = array(
      'activationBattery',
      'status',
      'refresh',
      'battery',
      'tempBattery',
      'onBattery',
      'offBattery',
      'dsled',
      'lanip',
      'isconnect',
      'isconnect2',
      'ssid',
      'ssid2',
      'wifiip',
      'wifiip2',
      'connect',
      'disconnect',
      'connect2',
      'disconnect2'
    );
    $cmds = $this->getCmd();
    foreach ($cmds as $cmd) {
      if (in_array($cmd->getLogicalId(), $logicalsCmds)) {
        $arrayCommands[] = array(
          'logicalId' => $cmd->getLogicalId(),
          'id' => $cmd->getId()
        );
      }
    }
    $jsonArray = json_decode($json, true);

    foreach ($arrayCommands as $command) {
      $logicalIdWithDelimiter = $command['logicalId'] . "::";
      foreach ($jsonArray as $key => $value) {
        if (strpos($key, $logicalIdWithDelimiter) !== false) {
          $newKey = str_replace($logicalIdWithDelimiter, $command['id'] . "::", $key);
          unset($jsonArray[$key]);
          $jsonArray[$newKey] = $value;
        }
      }
    }
    foreach ($jsonArray as $key => $value) {
      $this->setDisplay($key, $value);
    }
    $this->save(true);
  }

  public static function listConnections($interface = 1) {
    $interface = $interface - 1;
    log::add(__CLASS__, 'debug', 'Wifi enabled : ' . 'sudo nmcli -f SSID,SIGNAL,SECURITY,CHAN -t -m tabular dev wifi list ifname wlan' . $interface);
    $scanresult = shell_exec('sudo nmcli -f UUID,NAME,TYPE,ACTIVE,DEVICE -t -m tabular con');
    $results = explode("\n", (string) $scanresult);
    $return = array();
    foreach ($results as $result) {
      $conDetail = explode(':', str_replace('\:', "\0", rtrim($result, "\r")));
      if (count($conDetail) !== 5) {
        continue;
      }
      list($conUUID, $conName, $conType, $conActive, $conDevice) = str_replace("\0", ':', $conDetail);
      if ($conDevice === '') {
        $conDevice = trim((string) shell_exec('sudo nmcli -g connection.interface-name con show ' . escapeshellarg($conUUID)));
      }

      $return[] = array('UUID' => $conUUID, 'name' => $conName, 'type' => $conType, 'active' => $conActive, 'device' => $conDevice);
      log::add(__CLASS__, 'debug', json_encode($return));
    }

    return $return;
  }

  public static function removeConnection($UUID) {
    shell_exec('sudo nmcli con down ' . $UUID);
    shell_exec('sudo nmcli con del ' . $UUID);
    return True;
  }

  public static function getMac($_interface = 'eth0') {
    if ($_interface == 'eth0' && !file_exists('/sys/class/net/eth0')) {
      // Debian 13 names the on-board port end0.
      foreach (glob('/sys/class/net/en*') as $path) {
        $_interface = basename($path);
        break;
      }
    }
    $isLte = $_interface == 'ppp0' || strpos($_interface, 'ww') === 0;
    if ($_interface == 'ppp0' && !file_exists('/sys/class/net/ppp0')) {
      // Debian 13: the modem uses QMI, its data interface is wwu…
      $lte = trim((string) shell_exec("nmcli -t -f DEVICE,TYPE device | awk -F: '$2 == \"gsm\" {print $1; exit}' | xargs -r nmcli -g GENERAL.IP-IFACE device show 2>/dev/null"));
      if ($lte != '') {
        $_interface = $lte;
      }
    }
    $_interface = escapeshellarg($_interface);
    $interfaceIp = shell_exec("ip -4 -o addr show dev $_interface | awk '{print \$4}' | cut -d/ -f1 | grep -v '127.0.0.1'");
    if ($isLte && trim((string) $interfaceIp) === '') {
      $interfaceIp = shell_exec("ip -6 -o addr show dev $_interface to 2000::/3 scope global | awk '!/tentative|dadfailed/ {print \$4; exit}' | cut -d/ -f1");
    }
    $interfaceMac = shell_exec("sudo ip addr show $_interface | grep -i 'link/ether' | grep -o -E '([[:xdigit:]]{1,2}:){5}[[:xdigit:]]{1,2}' | sed -n 1p");
    return [$interfaceMac, $interfaceIp];
  }

  /* ----- FIN WIFI ----- */

  /* ----- DSLED ----- */

  public static function dsLed($demande = 'g on') {
    if (self::isNativeImage()) {
      $colors = array('g' => 'green', 'r' => 'red', 'b' => 'blue');
      $effects = array('on' => 'on', 'blink_fast' => 'fast', 'blink_slow' => 'slow', 'breathe' => 'breathe');
      $parts = explode(' ', trim($demande));
      if ($demande == 'off' || $demande == 'auto') {
        $mode = $demande;
      } elseif (count($parts) == 2 && isset($colors[$parts[0]]) && isset($effects[$parts[1]])) {
        $mode = $colors[$parts[0]] . '-' . $effects[$parts[1]];
      } else {
        throw new Exception(__('Animation de l\'anneau inconnue', __FILE__) . ' : ' . $demande);
      }
      self::nativeControl('ring', array('mode' => $mode));
      return;
    }
    $dsledExe = __DIR__ . '/../../resources/dsled/dsled';
    exec('sudo ' . $dsledExe . ' g off');
    exec('sudo ' . $dsledExe . ' r off');
    exec('sudo ' . $dsledExe . ' b off');
    exec('sudo pkill -9 dsled');
    if ($demande !== 'off') {
      exec('sudo ' . $dsledExe . ' ' . $demande);
    }
  }

  /* ----- FIN DSLED ----- */

  /* ----- BATTERY ----- */

  // Fuel gauge attribute. The driver keeps its historical name on Debian 13,
  // but the gauge is looked up by its I2C address there.
  public static function batteryGauge($_field) {
    $gauge = '/sys/class/power_supply/bq27546-0';
    if (self::isNativeImage()) {
      foreach (glob('/sys/bus/i2c/devices/0-0055/power_supply/*') as $path) {
        $gauge = $path;
        break;
      }
    }
    return exec('sudo cat ' . escapeshellarg($gauge . '/' . $_field));
  }

  public static function batteryPourcentage() {
    return self::batteryGauge('capacity');
  }

  public static function batteryStatusLuna() {
    return self::batteryGauge('status');
  }

  public static function batteryTemp() {
    return (float) self::batteryGauge('temp') / 10;
  }

  public static function cpuTemp() {
    if (self::isNativeImage()) {
      return self::nativeStatus('tempCPU');
    }
    $temp = exec('sudo cat /sys/class/thermal/thermal_zone0/temp');
    $temp = $temp / 1000;
    return $temp;
  }

  public static function batteryPowerAvg() {
    return self::batteryGauge('power_avg');
  }

  public static function batteryPowerCurrent() {
    return self::batteryGauge('health');
  }

  public static function batteryPresent() {
    return self::batteryGauge('present');
  }

  public static function activationBattery() {
    if (self::isNativeImage()) {
      // The charger driver owns the battery switch on Debian 13.
      return self::nativeStatus('activationBattery');
    }
    $battery = exec('sudo i2cget -f -y 0 0x6a 0x09');
    if ($battery == '0x44') {
      // ON
      return 1;
    } else if ($battery == '0x20') {
      // OFF
      return 0;
    }
  }

  public static function onBattery() {
    if (self::isNativeImage()) {
      return self::nativeControl('battery-on');
    }
    return exec('sudo i2cset -f -y 0 0x6a 0x09 0x44');
  }

  public static function offBattery() {
    if (self::isNativeImage()) {
      return self::nativeControl('battery-off');
    }
    return exec('sudo i2cset -f -y 0 0x6a 0x09 0x20');
  }

  /* ----- FIN BATTERY ----- */

  /* root etc Patch */

  public static function patchLuna($_type = null) {
    if (self::isNativeImage()) {
      // These patches target the factory Debian 11 system.
      return;
    }
    message::add(__CLASS__, __('Patch Luna', __FILE__));
    $arg = $_type === null ? '' : ' ' . escapeshellarg('--' . $_type);
    exec('sudo sh ' . escapeshellarg(__DIR__ . '/../../data/patchs/patchLuna.sh') . $arg, $output, $status);
    if ($status !== 0) {
      throw new Exception(__('Impossible d’appliquer les correctifs système Luna.', __FILE__));
    }
    self::installJeedomLTE();
    self::installFailover();
    message::add(__CLASS__, __('Patch Luna Fini', __FILE__));
  }

  /* fin patch */

  /* ----- SD ----- */



  public static function mountPersistent() {
    if (self::isNativeImage()) {
      // The image mounts the card on demand through /etc/fstab.
      return;
    }
    $fstabContent = shell_exec('cat /etc/fstab');
    $addPersistent = "/dev/mmcblk2 /media auto defaults,nofail 0 0";
    if (strpos($fstabContent, $addPersistent) === false) {
      $fstabContent .= "\n" . $addPersistent;
      shell_exec("echo '$fstabContent' | sudo tee /etc/fstab");
    }
  }

  public static function partitionSD() {
    if (self::isNativeImage()) {
      throw new Exception(__('Sur l\'image Debian 13, formater la carte micro-SD en ext4 depuis un ordinateur, puis l\'insérer dans la Luna.', __FILE__));
    }
    $sdSector = "/dev/mmcblk2";
    exec('sudo umount ' . $sdSector);
    message::add(__CLASS__, __('Partitionnage en cours', __FILE__));
    exec('sudo chmod +x ../../data/patchs/partitionSD.sh');
    exec('sudo ../../data/patchs/partitionSD.sh');
    message::add(__CLASS__, __('Carte SD bien partitionnée', __FILE__));
    self::mountSD();
    message::add(__CLASS__, __('Carte SD montée sur le système', __FILE__));
    self::mountPersistent();
    message::add(__CLASS__, __('Carte SD montée de manière persistente', __FILE__));
  }

  public static function checkPartitionSD() {
    if (self::isNativeImage()) {
      // udev only links an SD card holding an ext3 or ext4 file system.
      return self::presentSD();
    }
    return trim((string) shell_exec('sudo lsblk -dn -o FSTYPE /dev/mmcblk2 2>/dev/null')) === 'ext3';
  }

  public static function presentSD() {
    if (self::isNativeImage()) {
      return file_exists(self::NATIVE_SD);
    }
    $sdSector = "/dev/mmcblk2";
    if (file_exists($sdSector)) {
      return true;
    }
    return false;
  }


  public static function isMountedSD() {
    if (self::isNativeImage()) {
      return trim(exec('findmnt -n -t ext3,ext4 -o TARGET ' . self::NATIVE_SD_MOUNT)) != '';
    }
    $sdSector = "/dev/mmcblk2";
    $montage = "/media";
    $mount = exec('mount | grep ' . $sdSector);
    if ($mount == "") {
      return false;
    } else {
      return true;
    }
  }

  public static function BackupOkInSd() {
    if (self::isNativeImage()) {
      return config::byKey('backup::path') == self::NATIVE_SD_BACKUP;
    }
    if (config::byKey('backup::path') == "/media") {
      return true;
    } else {
      return false;
    }
  }

  public static function mountSD() {
    if (self::isNativeImage()) {
      self::nativeControl('backup-sd');
      return;
    }
    $sdSector = "/dev/mmcblk2";
    $montage = "/media";
    if (self::isMountedSD()) {
      return;
    }
    exec('sudo umount ' . $sdSector);
    exec('sudo mount ' . $sdSector . ' ' . $montage);
    exec('sudo chmod 775 ' . $montage);
    exec('sudo chown www-data:www-data -R ' . $montage);
  }

  public static function changeBackupToSD() {
    if (self::isNativeImage()) {
      self::nativeControl('backup-sd');
      config::save('backup::path', self::NATIVE_SD_BACKUP);
      return;
    }
    self::mountSD();
    $montage = "/media";
    config::save('backup::path', $montage);
    exec('sudo chmod 775 ' . $montage);
    exec('sudo chown www-data:www-data -R ' . $montage);
  }

  public static function changeBackupToEmmc() {
    if (self::isNativeImage()) {
      config::save('backup::path', 'backup');
      return;
    }
    if (luna::BackupOkInSd()) {
      $montage = "/var/www/html/backup/";
      config::save('backup::path', $montage);
    }
  }

  /* ----- FIN SD ----- */

  /* ------ DEBUT LORA ----- */

  public static function formatUid($UID) {
    $UID = substr($UID, -16);
    log::add(__CLASS__, 'debug', 'UID -18 > ' . $UID);
    $UID = str_replace('x', '', $UID);
    log::add(__CLASS__, 'debug', 'UID replace > ' . $UID);
    return $UID;
  }

  /* Every native Luna has the SPI bus: keep the LoRa tab, and its retry button,
   * when a probe failed, instead of hiding a module that is present. */
  public static function loraTabVisible() {
    if (self::isNativeImage()) {
      return file_exists('/dev/spidev0.0');
    }
    return luna::detectedLora();
  }

  public static function detectedLora() {
    if (self::isNativeImage()) {
      // luna-lora.service records the concentrator EUI once it has found it.
      $eui = is_readable(self::NATIVE_LORA_EUI) ? trim(file_get_contents(self::NATIVE_LORA_EUI)) : '';
      if (!preg_match('/^[0-9a-f]{16}$/', $eui)) {
        return false;
      }
      if (config::byKey('gatewayUID', 'luna') !== $eui) {
        config::save('gatewayUID', $eui, 'luna');
      }
      return true;
    }
    if (config::byKey('gatewayUID', 'luna', null) == null) {
      $UID = exec('cd /usr/bin/lora && sudo ./chip_id -d /dev/spidev32766.0 | grep -io "concentrator EUI: 0x*[0-9a-fA-F][0-9a-fA-F]*\+"');
      if ($UID != "") {
        config::save('gatewayUID', luna::formatUid($UID), 'luna');
        log::add(__CLASS__, 'debug', 'UID > ' . $UID);
        return true;
      } else {
        config::save('gatewayUID', false, 'luna');
        return false;
      }
    } elseif (config::byKey('gatewayUID', 'luna', null) == false) {
      return false;
    } else {
      return true;
    }
  }

  public static function loraServiceActif() {
    if (self::isNativeImage()) {
      return trim(exec('systemctl is-active ' . self::NATIVE_LORA_SERVICE)) == 'active';
    }
    $loraService = exec('sudo systemctl is-active lora.service');

    if ($loraService == "activating") {
      return true;
    } else {
      return false;
    }
  }

  public static function loraSwitchMaj($actived = "active") {
    if (self::isNativeImage()) {
      // udev starts the image's forwarder: masking is the only lasting stop.
      if ($actived == "active") {
        message::add(__CLASS__, __('Activation Lora', __FILE__));
        exec('sudo systemctl unmask ' . self::NATIVE_LORA_SERVICE);
        exec('sudo systemctl restart --no-block ' . self::NATIVE_LORA_SERVICE);
      } else {
        message::add(__CLASS__, __('Désactivation Lora', __FILE__));
        exec('sudo systemctl mask --now ' . self::NATIVE_LORA_SERVICE);
      }
      return;
    }
    if ($actived == "active") {
      message::add(__CLASS__, __('Activation Lora', __FILE__));
      exec('sudo cp ' . __DIR__ . '/../../data/patchs/lora/lora.service /etc/systemd/system/');
      exec('sudo chmod 755 /etc/systemd/system/lora.service');
      exec('sudo systemctl daemon-reload');
      exec('sudo systemctl enable lora.service');
      exec('sudo systemctl start lora.service > /dev/null 2>/dev/null &');
    } else {
      message::add(__CLASS__, __('Désactivation Lora', __FILE__));
      exec('sudo systemctl disable --now lora.service > /dev/null 2>/dev/null &');
    }
  }

  public static function configurationLora() {
    if (self::isNativeImage()) {
      // The service writes the EUI into /run/luna-lora/global_conf.json itself.
      return true;
    }
    $uid = config::byKey('gatewayUID', 'luna');
    log::add(__CLASS__, 'debug', 'UID config > ' . $uid);
    if ($uid) {
      $json = file_get_contents(__DIR__ . "/../../data/patchs/lora/global_conf.json");
      $parseJson = json_decode($json, true);
      $parseJson['gateway_conf']['gateway_ID'] = $uid;
      log::add(__CLASS__, 'debug', 'json globalConfig > ' . json_encode($parseJson));
      file_put_contents(__DIR__ . "/../../data/patchs/lora/global_conf.json", json_encode($parseJson));
      exec("sudo cp " . __DIR__ . "/../../data/patchs/lora/global_conf.json /usr/bin/lora/global_conf.json");
      return true;
    } else {
      return false;
    }
  }

  public static function installLora() {
    if (self::isNativeImage()) {
      luna::detectedLora();
      return;
    }
    if (luna::detectedLora()) {
      message::add(__CLASS__, __('Installation de la partie Lora, car puce Lora detecté', __FILE__));
      if (luna::configurationLora()) {
        sleep(3);
        luna::loraSwitchMaj();
      }
    }
  }

  public static function reconfigPacketForwarder() {
    if (self::isNativeImage()) {
      // A restart probes the concentrator again and rewrites its EUI.
      exec('sudo systemctl unmask ' . self::NATIVE_LORA_SERVICE);
      exec('sudo systemctl restart ' . self::NATIVE_LORA_SERVICE, $output, $code);
      if ($code != 0) {
        throw new Exception(__('Le relais LoRa n\'a pas démarré, voir journalctl -u luna-lora.service', __FILE__));
      }
      // A failed probe skips the service without error: report it.
      if (!luna::detectedLora()) {
        throw new Exception(__('Aucun concentrateur LoRa détecté, voir journalctl -u luna-lora.service', __FILE__));
      }
      return true;
    }
    shell_exec('sudo systemctl disable --now lora.service > /dev/null 2>/dev/null &');
    $UID = exec('cd /usr/bin/lora && sudo ./chip_id -d /dev/spidev32766.0 | grep -io "concentrator EUI: 0x*[0-9a-fA-F][0-9a-fA-F]*\+"');
    if ($UID != "") {
      config::save('gatewayUID', luna::formatUid($UID), 'luna');
      log::add('luna', 'debug', 'UID > ' . $UID);
    } else {
      config::save('gatewayUID', false, 'luna');
      return false;
    }
    if (luna::configurationLora()) {
      sleep(3);
      luna::loraSwitchMaj();
    }
  }

  /* ----- FIN LORA ------ */

  /* ----- DEBUT 4G ----- */

  private static function installJeedomLTE() {
    $dir = __DIR__ . '/../../data/patchs/';
    $files = array(
      'root/usr/bin/jeedomLTE' => array('0755', '/usr/bin/jeedomLTE'),
      'lte/jeedomLTE.service' => array('0644', '/etc/systemd/system/jeedomLTE.service')
    );
    // install -C laisse les fichiers identiques en place. -v ne liste que les copies.
    $changes = array();
    foreach ($files as $file => list($mode, $target)) {
      exec('sudo install -Cv -m ' . $mode . ' ' . escapeshellarg($dir . $file) . ' ' . escapeshellarg($target), $changes, $status);
      if ($status !== 0) {
        throw new Exception(__('Impossible d’installer le service LTE.', __FILE__));
      }
    }
    // ExecStop coupe physiquement le modem. Ne redémarrer que si nécessaire.
    if ($changes) {
      exec('sudo systemctl daemon-reload && sudo systemctl try-restart jeedomLTE.service', $output, $status);
      if ($status !== 0) {
        throw new Exception(__('Impossible de mettre à jour le service LTE.', __FILE__));
      }
    }
  }

  public static function scanLTEModule() {
    if (self::isNativeImage()) {
      // USB bus numbers differ on Debian 13: ask ModemManager, fed by jeedomLTE.
      self::startJeedomLTE(true);
      if (strpos((string) shell_exec('sudo mmcli -L'), 'ModemManager') !== false) {
        message::add(__CLASS__, __('Puce LTE détecté.', __FILE__));
        config::save('4G', 'OK', 'luna');
        return true;
      }
      message::add(__CLASS__, __('Puce LTE non-détecté. Si un modem est présent, relancer la détection dans 2 minutes.', __FILE__));
      config::save('4G', 'NOK', 'luna');
      return false;
    }
    $TTYLTE = exec('sudo find  /sys/devices/platform/ -name "ttyUSB*" | grep "2-1\.1\/" | grep "2-1\.1:1\.2" | grep -v "tty\/"');
    if ($TTYLTE != "") {
      message::add(__CLASS__, __('Puce LTE détecté.', __FILE__));
      config::save('4G', 'OK', 'luna');
      return true;
    } else {
      message::add(__CLASS__, __('Detection de la puce LTE en cours cela peux prendre 2 minutes un message vous avertira une fois le scan fini', __FILE__));
      $ltetrouver = exec('sudo cat /boot/jeedomLTE');
      if ($ltetrouver == 1) {
        message::add(__CLASS__, __('Detection de la puce LTE fini > puce trouvé', __FILE__));
      } elseif ($ltetrouver == 2) {
        message::add(__CLASS__, __('Detection de la puce LTE fini > puce non presente', __FILE__));
      } else {
        message::add(__CLASS__, __('Erreur lors de la detection de la puce LTE', __FILE__));
      }
      $TTYLTE = exec('sudo find  /sys/devices/platform/ -name "ttyUSB*" | grep "2-1\.1\/" | grep "2-1\.1:1\.2" | grep -v "tty\/"');
      if ($TTYLTE != "") {
        message::add(__CLASS__, __('Puce LTE détecté. Vous pouvez configurer votre operateur depuis la configuration du plugin.', __FILE__));
        config::save('4G', "OK", 'luna');
        return true;
      } else {
        message::add(__CLASS__, __('Puce LTE non-détecté.', __FILE__));
        config::save('4G', "NOK", 'luna');
        return false;
      }
    }
  }

  public static function verifLTEScript() {
    $ltetrouver = exec('sudo cat /boot/jeedomLTE');
    if ($ltetrouver == 1) {
      config::save('isLte', 'LTE', 'luna');
      message::add(__CLASS__, __('Détection de la puce LTE fini > Puce trouvée', __FILE__));
    } elseif ($ltetrouver == 2) {
      config::save('isLte', 'NOLTE', 'luna');
      message::add(__CLASS__, __('Détection de la puce LTE fini > Puce non presente', __FILE__));
    }
  }

  public static function isLTELuna() {
    $maxWaitTime = 60;
    $startTime = time();
    while (time() - $startTime < $maxWaitTime) {
      luna::verifLTEScript();
      $isLte = config::byKey('isLte', 'luna', null);
      if ($isLte != null) {
        return $isLte;
      }
      usleep(500000);
    }
    return null;
  }

  /**
   * Relance une détection complète du modem, sans attendre son résultat :
   * sans modem, jeedomLTE conclut en 5 min 30 environ (allumage 40 s, attente 60 s,
   * puis 5 relances de 45 s). La page suit l'avancement avec lteDetectionStatus().
   */
  public static function detectLte() {
    config::remove('isLte', 'luna');
    config::remove('4G', 'luna');
    shell_exec('sudo rm -f /boot/jeedomLTE');
    luna::startJeedomLTE();
    return true;
  }

  /**
   * Résultat de la détection lancée par detectLte(), sans attente :
   * 'LTE', 'NOLTE' ou null tant que jeedomLTE n'a pas conclu.
   */
  public static function lteDetectionStatus() {
    return luna::checkLunaLte(false);
  }

  public static function detectedLte() {
    $scan = config::byKey('4G', 'luna', null);
    if ($scan == null) {
      log::add(__CLASS__, 'debug', 'SCAN');
      return 'scan';
    } elseif ($scan == "NOK") {
      log::add(__CLASS__, 'debug', 'NOK');
      return false;
    } else {
      log::add(__CLASS__, 'debug', 'OK');
      return true;
    }
  }

  // public static function installLte() {
  //   message::add(__CLASS__, __('LTE > Merci de lancer la détection depuis le plugin Luna', __FILE__));
  // }

  // Certains forfaits ne fournissent qu'une IPv6. Une seule famille suffit.
  private static function lteIpSettings() {
    return array(
      'ipv4.method' => 'auto',
      'ipv6.method' => 'auto',
      'ipv4.may-fail' => 'yes',
      'ipv6.may-fail' => 'yes',
      // Un ancien profil peut interdire la route de secours même en mode automatique.
      'ipv4.never-default' => 'no',
      'ipv6.never-default' => 'no'
    );
  }

  public static function configjsonlte() {
    $isLte = config::byKey('isLte', 'luna', null);
    if ($isLte == 'NOLTE' || $isLte == null) {
      return;
    }
    $luna = eqLogic::byLogicalId('wifi', __CLASS__);
    if (!is_object($luna)) {
      return;
    }
    $apn = trim((string) $luna->getConfiguration('lteApn'));
    $settings = array(
      'gsm.auto-config' => 'no',
      'gsm.apn' => $apn,
      'gsm.username' => $luna->getConfiguration('lteUser'),
      'gsm.password' => $luna->getConfiguration('ltePassword'),
      'gsm.pin' => $luna->getConfiguration('ltePin'),
      'connection.multi-connect' => '3',
      'connection.autoconnect-retries' => '0',
      'connection.auth-retries' => '0'
    );
    if (self::isNativeImage()) {
      // Effacer aussi l'ancien APN d'attachement quand on revient au choix de l'opérateur.
      $settings['gsm.initial-eps-bearer-apn'] = $apn;
      $settings['gsm.initial-eps-bearer-configure'] = $apn === '' ? 'no' : 'yes';
    }

    $settings += self::lteIpSettings();
    exec('sudo nmcli -g NAME connection show', $profiles, $status);
    $matches = count(array_keys($profiles, 'JeedomLTE', true));
    if ($status !== 0 || $matches > 1) {
      throw new Exception(__('Impossible d’identifier le profil JeedomLTE.', __FILE__));
    }
    $command = $matches === 1
      ? 'sudo nmcli connection modify id JeedomLTE'
      : "sudo nmcli connection add type gsm ifname '*' con-name JeedomLTE connection.autoconnect no";
    foreach ($settings as $key => $value) {
      $command .= ' ' . $key . ' ' . escapeshellarg((string) $value);
    }
    exec($command, $output, $status);
    if ($status !== 0) {
      throw new Exception(__('NetworkManager a refusé la configuration LTE.', __FILE__));
    }
    if ($luna->getConfiguration('lteActivation') == 1) {
      luna::scanLTEModule();
    }
    luna::lteSwitchMaj();
  }

  public static function lteSwitchMaj() {
    $luna = eqLogic::byLogicalId('wifi', __CLASS__);
    if (is_object($luna)) {
      $actived = $luna->getConfiguration('lteActivation');
    }
    if ($actived == true) {
      message::add(__CLASS__, __('Activation LTE, la premiere connexion peut prendre 10 minutes.', __FILE__));
      log::add(__CLASS__, 'debug', 'Activation LTE');
      //Encore utile ?
      //exec('sudo lteSearch');
      exec('sudo nmcli connection modify JeedomLTE connection.autoconnect yes');
      exec("sudo nmcli connection up JeedomLTE");
    } else {
      message::add(__CLASS__, __('Désactivation Data LTE', __FILE__));
      log::add(__CLASS__, 'debug', 'Désactivation Data LTE');
      exec('sudo nmcli connection modify JeedomLTE connection.autoconnect no');
      exec("sudo nmcli connection down JeedomLTE");
    }
  }

  public static function configurationPortSms() {
    $pluginSms = plugin::byId('sms');
    if (is_object($pluginSms)) {
      config::save('port', '/dev/ttyLuna-Lte', 'sms');
    }
  }

  public static function recuperationConfigModem() {
    $getModemList = exec('sudo mmcli -L -J');
    $modemList = json_decode($getModemList, true);
    if (preg_match('~/Modem/([0-9]+)$~', $modemList['modem-list'][0] ?? '', $matches)) {
      $modemNumber = $matches[1];
      $modem       = exec("sudo mmcli --modem=$modemNumber -J");
      $modem       = json_decode($modem, true)['modem'] ?? null;
      // Le modem peut être en cours d’initialisation ou disparaître entre les deux lectures.
      if (!isset($modem['generic']['state']) || $modem['generic']['state'] === 'initializing') {
        return false;
      }

      $imei                   = $modem['3gpp']['imei'] ?? '--';
      $operatorName           = $modem['3gpp']['operator-name'] ?? '--';
      $signalPercent          = $modem['generic']['signal-quality']['value'] ?? '--';
      $state                  = $modem['generic']['state'];
      $stateFailedReason      = $modem['generic']['state-failed-reason'] ?? '--';

      $unlockRequired         = $modem['generic']['unlock-required'] ?? '--';
      // sim-pin2 only guards fixed dialing numbers and blocks nothing.
      $unlockRequiredLabel    = in_array($unlockRequired, array('sim-pin', 'sim-puk'), true) ? $unlockRequired : '--';
      $unlockRetries          = $modem['generic']['unlock-retries'] ?? array();

      $simID = false;
      $simPath = $modem['generic']['sim'] ?? '';
      log::add(__CLASS__, 'debug', 'simID string > ' . $simPath);
      if ($stateFailedReason == 'sim-missing') {
        $stateFailedReasonLabel = '{{SIM absente}}';
      } else {
        $stateFailedReasonLabel = $stateFailedReason;
        if (preg_match('~/SIM/([0-9]+)$~', $simPath, $matches)) {
          $simID = $matches[1];
        }
      }
      log::add(__CLASS__, 'debug', 'simID string > ' . $simID);

      log::add(__CLASS__, 'debug', 'IMEI > ' . $imei);
      log::add(__CLASS__, 'debug', 'OPERATOR NAME > ' . $operatorName);
      log::add(__CLASS__, 'debug', 'SIGNAL PERCENT > ' . $signalPercent);
      log::add(__CLASS__, 'debug', 'STATE > ' . $state);
      log::add(__CLASS__, 'debug', 'STATE FAILED REASON > ' . $stateFailedReason);
      log::add(__CLASS__, 'debug', 'UNLOCK REQUIRED > ' . $unlockRequired);
      log::add(__CLASS__, 'debug', 'UNLOCK RETRIES > ' . print_r($unlockRetries, true));

      return [
        'imei'                   => $imei,
        'operatorName'           => $operatorName,
        'signalPercent'          => $signalPercent,
        'state'                  => $state,
        'stateFailedReason'      => $stateFailedReason,
        'stateFailedReasonLabel' => $stateFailedReasonLabel,
        'unlockRequired'         => $unlockRequiredLabel,
        'unlockRetries'          => $unlockRetries,
        'simID'                  => $simID
      ];
    }
    return false;
  }

  public static function unlockSim($_pin) {
    log::add(__CLASS__, 'debug', 'UNLOCK SIM > ' . $_pin);
    $eqLogic = eqLogic::byLogicalId('wifi', __CLASS__);
    if (is_object($eqLogic)) {
      $eqLogic->setConfiguration('ltePin', $_pin);
      $eqLogic->save(true);
    }
    $modem = self::recuperationConfigModem();
    if ($modem && $modem['simID']) {
      $unlockCmd = 'sudo mmcli -i ' . $modem['simID'] . ' --pin=' . $_pin;
      log::add(__CLASS__, 'debug', 'UNLOCK SIM CMD > ' . $unlockCmd);
      return shell_exec($unlockCmd);
    }
    return false;
  }

  public static function jeedomLTEState() {
    return exec('sudo systemctl is-active jeedomLTE.service');
  }

  public static function startJeedomLTE($_automatic = false) {
    // Seule une détection négative doit empêcher le démarrage automatique.
    if (!$_automatic || trim((string) shell_exec('sudo cat /boot/jeedomLTE 2>/dev/null')) !== '2') {
      shell_exec('sudo systemctl enable --now' . ($_automatic ? ' --no-block' : '') . ' jeedomLTE.service');
    }
    return self::jeedomLTEState();
  }

  public static function stopJeedomLTE() {
    shell_exec('sudo systemctl stop jeedomLTE.service');
    return self::jeedomLTEState();
  }

  public static function waitLuna($_method, $_params = null) {
    $maxWaitTime = 60;
    $startTime = time();
    $result = null;
    $reflectedMethod = new ReflectionMethod(__CLASS__, $_method);
    $acceptsParams = $reflectedMethod->getNumberOfParameters() > 0;
    while (time() - $startTime < $maxWaitTime) {
      if ($acceptsParams && $_params !== null) {
        $result = self::$_method($_params);
      } else {
        $result = self::$_method();
      }
      if ($result != null) {
        break;
      } else {
        usleep(500000);
      }
    }
    return $result;
  }

  /**
   * Lit le résultat de jeedomLTE dans /boot/jeedomLTE (1 = modem, 2 = pas de modem)
   * en attendant au plus $_maxWaitTime secondes que le fichier apparaisse.
   * Retourne 'LTE', 'NOLTE' ou null si la détection n'a pas abouti.
   */
  public static function checkLunaLte($_wait = true, $_maxWaitTime = 180) {
    $waitFileExist = (trim(shell_exec('sudo test -f /boot/jeedomLTE && echo "exists" || echo "not exists"')) == "exists");
    if (!$waitFileExist && $_wait) {
      $startTime = time();
      log::add('luna', 'debug', 'Attente du fichier /boot/jeedomLTE');
      while (time() - $startTime < $_maxWaitTime) {
        if (trim(shell_exec('sudo test -f /boot/jeedomLTE && echo "exists" || echo "not exists"')) == "exists") {
          $waitFileExist = true;
          break;
        }
        usleep(500000);
      }
    }
    if ($waitFileExist) {
      $isLte = trim(shell_exec('sudo cat /boot/jeedomLTE'));
      if ($isLte == "2") {
        config::save('isLte', 'NOLTE', 'luna');
        return 'NOLTE';
      }
      if ($isLte == "1") {
        config::save('isLte', 'LTE', 'luna');
        return 'LTE';
      }
    }
    // Fichier absent (détection en cours) ou pas encore écrit : on ne conclut pas
    log::add('luna', 'debug', 'Detection LTE non aboutie, isLte reste indetermine');
    return null;
  }

  //Todo a supprimer dans l'avenir
  // public static function cronHourly() {
  //   // executer LTE si pas de ppp0 dans un ifconfig
  //   $ifconfig = shell_exec('sudo ifconfig');
  //   if (strpos($ifconfig, 'ppp0') === false) {
  //     luna::configjsonlte();
  //   }
  // }


  /* ------ FIN 4G ----- */

  /* ----- DEBUT SMS  ----- */

  public static function listGlobalSMS() {
    $list = self::listSMS();
    $return = [];
    foreach ($list as $sms) {
      $sms = self::readSMS($sms);
      $return[] = $sms;
    }
    return $return;
  }

  public static function listSMS() {
    $list = shell_exec('sudo mmcli -m any --messaging-list-sms');
    $list = explode("\n", $list);
    $listSMS = [];
    foreach ($list as $sms) {
      if (preg_match('/\/org\/freedesktop\/ModemManager1\/SMS\/[0-9]+/', $sms)) {
        $sms = explode('/', $sms);
        $sms = $sms[5];
        $sms = explode(' ', $sms);
        $sms = $sms[0];
        $listSMS[] = $sms;
      }
    }
    return $listSMS;
  }

  public static function readSMS($sms) {
    $sms = shell_exec('sudo mmcli -s ' . $sms);
    $list = explode("\n", $sms);
    $listSMS = [];
    foreach ($list as $sms) {
      if (preg_match('/Content    |    number:/', $sms)) {
        $sms = explode(':', $sms);
        $sms = $sms[1];
        $sms = trim($sms);
        $listSMS['number'] = $sms;
      }
      if (preg_match('/text:/', $sms)) {
        $sms = explode(':', $sms);
        $sms = $sms[1];
        $sms = trim($sms);
        $listSMS['text'] = $sms;
      }
      if (preg_match('/smsc:/', $sms)) {
        $sms = explode(':', $sms);
        $sms = $sms[1];
        $sms = trim($sms);
        $listSMS['smsc'] = $sms;
      }
      if (preg_match('/state:/', $sms)) {
        $sms = explode(':', $sms);
        $sms = $sms[1];
        $sms = trim($sms);
        $listSMS['state'] = $sms;
      }
    }
    return $listSMS;
  }

  public static function deleteSMS($sms) {
    shell_exec('sudo mmcli -m any --messaging-delete-sms=' . (int) $sms);
  }

  public static function sendSMS($number, $text) {
    // ModemManager renumbers the modem after each USB reset: use whichever is present.
    $create = "text='" . str_replace("'", "’", $text) . "',number='" . preg_replace('/[^0-9+]/', '', $number) . "'";
    $sms = shell_exec('sudo mmcli -m any --messaging-create-sms=' . escapeshellarg($create));
    log::add(__CLASS__, 'debug', 'SMS > ' . $sms);
    if (preg_match('/\/org\/freedesktop\/ModemManager1\/SMS\/[0-9]+/', $sms)) {
      log::add(__CLASS__, 'debug', 'SMS > OK');
      $sms = explode('/', $sms);
      $smsNumber = trim($sms[5]);
    }
    log::add(__CLASS__, 'debug', 'SMS > ' . $smsNumber);
    log::add(__CLASS__, 'debug', 'SMS > sudo mmcli -s ' . $smsNumber . ' --send');
    shell_exec('sudo mmcli -s ' . $smsNumber . ' --send');
  }

  /* ----- FIN SMS ----- */
  /* ----- Outils d'aministration ----- */
  public static function reloadConfig() {
    if (self::isNativeImage()) {
      shell_exec('sudo rm -f /boot/jeedomLTE');
      config::remove('isLte', 'luna');
      plugin::byId('luna')->callInstallFunction('install');
      return;
    }
    shell_exec('sudo rm /boot/jeedomLTE');
    self::startJeedomLTE();
    plugin::byId('luna')->callInstallFunction('install');
  }

  public static function readModemSysClass() {
    $modem = array();
    $modem['ltepwr'] = shell_exec('sudo cat /sys/class/leds/ltepwr/brightness');
    $modem['lteldo'] = shell_exec('sudo cat /sys/class/leds/lteldo/brightness');
    $modem['lterst'] = shell_exec('sudo cat /sys/class/leds/lterst/brightness');

    return $modem;
  }

  /* ----- Fin Outils d'aministration ----- */

  public static function switchHost($activated = true) {
    if (self::isNativeImage()) {
      // The image owns /etc/hosts and NetworkManager.
      return;
    }
    //exec("sudo apt remove -y dnsmasq");
    exec("sudo sed -i 's/managed=false/managed=true/g' /etc/NetworkManager/NetworkManager.conf");
    exec("sudo sed 's/^auto/#&/' -i /etc/network/interfaces");
    exec("sudo sed 's/^iface/#&/' -i /etc/network/interfaces");
    if ($activated === true) {
      message::add(__CLASS__, __('Patch du localhost', __FILE__));
      exec("sudo chattr -i /etc/hosts");
      exec("sudo cp " . __DIR__ . "/../../data/patchs/hosts /etc/hosts");
      $hostname = trim(file_get_contents('/etc/hostname'));
      if ($hostname !== 'JeedomLuna') {
        exec('sudo sed -i "s|JeedomLuna|' . $hostname . '|g" /etc/hosts');
      }
    } else {
      exec("sudo chattr -i /etc/hosts");
    }
  }

  /* ----- DEBUT Advanced ----- */
  public static function changeRootPassword($newPassword) {
    $escapedPassword = escapeshellarg($newPassword);
    exec("echo 'root:$escapedPassword' | sudo chpasswd");
    return true;
  }

  /**
   * Without type (plugin install and update), apply the saved profile again, or
   * "light" when none was chosen, so that every box is protected.
   */
  public static function applyLogRotate($type = "") {
    $eqLogic = eqLogic::byLogicalId('wifi', __CLASS__);
    $automatic = ($type == "");
    if ($automatic) {
      $type = is_object($eqLogic) ? $eqLogic->getConfiguration('logRotate', 'light') : 'light';
      if (!in_array($type, array('light', 'heavy'), true)) {
        $type = 'light';
      }
    }
    // Validate before touching /etc/logrotate.conf: an unknown type used to leave
    // the template placeholders (var.periodrotate...) in place and break logrotate.
    switch ($type) {
      case 'light':
        $newValues = [
          'var.periodrotate' => 'daily',
          'var.periodbacklog' => '2',
          'var.maxlogsize' => 'maxsize 250M'
        ];
        break;
      case 'heavy':
        // Always keep a size cap: without it a log flood (e.g. kernel WiFi driver
        // traces) fills the disk before the weekly rotation.
        $newValues = [
          'var.periodrotate' => 'weekly',
          'var.periodbacklog' => '4',
          'var.maxlogsize' => 'maxsize 1G'
        ];
        break;
      default:
        return false;
    }

    if (is_object($eqLogic)) {
      $eqLogic->setConfiguration('logRotate', $type);
      $eqLogic->save(true);
    }
    $src  = __DIR__ . '/../../resources/logrotate.conf';
    $dest = '/etc/logrotate.conf';
    shell_exec("sudo cp " . escapeshellarg($src) . " " . escapeshellarg($dest));
    foreach ($newValues as $var => $value) {
      $cmd = sprintf(
        "sudo sed -i 's|%s|%s|g' %s",
        $var,
        $value,
        escapeshellarg($dest)
      );
      shell_exec($cmd);
    }

    // Directives set inside /etc/logrotate.d/rsyslog override the global ones.
    // Debian ships "weekly" and "rotate 4" there, so the period and backlog of the
    // profile never applied to syslog, kern.log, messages... Remove them, along with
    // any size limit added by hand, so that the profile fully applies.
    $rsyslog = '/etc/logrotate.d/rsyslog';
    if (file_exists($rsyslog)) {
      shell_exec("sudo sed -i -E '/^[[:space:]]*(hourly|daily|weekly|monthly|yearly|rotate|size|minsize|maxsize)([[:space:]]|$)/d' " . escapeshellarg($rsyslog));
    }

    self::setLogRotateHourly();
    // Force the rotation only on user request: at each plugin update it would
    // needlessly drop archives. Oversized logs are rotated in both cases.
    shell_exec('sudo /usr/sbin/logrotate ' . ($automatic ? '' : '-f ') . '/etc/logrotate.conf > /dev/null 2>&1 &');
    return true;
  }

  /**
   * Run logrotate every hour so that "maxsize" is checked often enough.
   * On Debian with systemd, /etc/cron.daily/logrotate exits immediately
   * ("skip in favour of systemd timer"), so moving it to cron.hourly has no
   * effect: the systemd timer itself must be made hourly.
   */
  private static function setLogRotateHourly() {
    if (is_dir('/run/systemd/system')) {
      $tmp = jeedom::getTmpFolder(__CLASS__) . '/logrotate-timer-hourly.conf';
      file_put_contents($tmp, "[Timer]\nOnCalendar=\nOnCalendar=hourly\nAccuracySec=1m\nPersistent=true\n");
      shell_exec('sudo mkdir -p /etc/systemd/system/logrotate.timer.d');
      shell_exec('sudo cp ' . escapeshellarg($tmp) . ' /etc/systemd/system/logrotate.timer.d/luna-hourly.conf');
      shell_exec('sudo chmod 644 /etc/systemd/system/logrotate.timer.d/luna-hourly.conf');
      unlink($tmp);
      shell_exec('sudo systemctl daemon-reload');
      shell_exec('sudo systemctl enable logrotate.timer > /dev/null 2>&1');
      shell_exec('sudo systemctl restart logrotate.timer');
      // Remove the cron.hourly entry left by older fixes: either the Debian daily
      // script (no-op under systemd) or a broken one-line "#!/bin/sh /usr/sbin/logrotate ..."
      shell_exec('sudo rm -f /etc/cron.hourly/logrotate');
      return;
    }
    if (file_exists('/etc/cron.daily/logrotate')) {
      shell_exec('sudo mv -f /etc/cron.daily/logrotate /etc/cron.hourly/logrotate');
    } else {
      $tmp = jeedom::getTmpFolder(__CLASS__) . '/logrotate-cron-hourly';
      file_put_contents($tmp, "#!/bin/sh\n/usr/sbin/logrotate /etc/logrotate.conf\n");
      shell_exec('sudo cp ' . escapeshellarg($tmp) . ' /etc/cron.hourly/logrotate');
      unlink($tmp);
    }
    shell_exec('sudo chmod 755 /etc/cron.hourly/logrotate');
  }

  public static function applyFsreset($type = "") {
    self::notOnNativeImage();
    $eqLogic = eqLogic::byLogicalId('wifi', __CLASS__);
    if (is_object($eqLogic)) {
      if ($type == "") {
        $type = $eqLogic->getConfiguration('fsReset', 'activateFsreset');
      } else {
        $eqLogic->setConfiguration('fsReset', $type);
        $eqLogic->save(true);
      }
    }
    $filePath = '/var/www/html/plugins/luna/data/patchs/root/etc/rc.button/battery_power_switch';

    if (!file_exists($filePath)) {
      log::add(__CLASS__, 'error', "Fichier non trouvé : $filePath");
    } else {
      if ($type == 'desactivateFsreset') {
        log::add(__CLASS__, 'debug', "Commenter la ligne fsreset dans $filePath");
        shell_exec("sudo sed -i 's/^\\([[:space:]]*\\)\\(#\\?\\)[[:space:]]*fsreset$/\\1#fsreset/' " . escapeshellarg($filePath));
      } elseif ($type == 'activateFsreset') {
        log::add(__CLASS__, 'debug', "Décommenter la ligne fsreset dans $filePath");
        shell_exec("sudo sed -i 's/^\\([[:space:]]*\\)\\(#\\?\\)[[:space:]]*fsreset$/\\1fsreset/' " . escapeshellarg($filePath));
      } else {
        log::add(__CLASS__, 'warning', "Type inconnu pour fsreset : $type");
      }
    }
    luna::patchLuna('update');
    return true;
  }

  private static function installFailover() {
    $dir = __DIR__ . '/../../resources/';
    $unit = self::isNativeImage() ? 'failover-native.service' : 'failover.service';
    $files = array(
      'failover.sh' => array('0755', '/usr/local/bin/failover.sh'),
      $unit => array('0644', '/etc/systemd/system/failover.service'),
      'luna-lte-dispatcher' => array('0755', '/etc/NetworkManager/dispatcher.d/90-luna-lte')
    );
    foreach ($files as $file => list($mode, $target)) {
      exec('sudo install -D -m ' . $mode . ' ' . escapeshellarg($dir . $file) . ' ' . escapeshellarg($target), $output, $status);
      if ($status !== 0) {
        throw new Exception(__('Impossible d’installer la gestion de la bascule réseau.', __FILE__));
      }
    }
    exec('sudo systemctl daemon-reload');

    // Migrer uniquement le profil GSM du plugin, sans réactiver la connexion en cours.
    exec('sudo nmcli -t --escape no -f NAME,TYPE connection show', $profiles, $status);
    if ($status === 0 && count(preg_grep('/^JeedomLTE:/', $profiles)) === 1 && in_array('JeedomLTE:gsm', $profiles, true)) {
      $command = 'sudo nmcli connection modify id JeedomLTE';
      foreach (self::lteIpSettings() as $key => $value) {
        $command .= ' ' . $key . ' ' . $value;
      }
      exec($command, $output, $status);
      if ($status !== 0) {
        log::add(__CLASS__, 'warning', __('Impossible de mettre à jour le profil IP de JeedomLTE.', __FILE__));
      }
    }
    exec('sudo /usr/local/bin/failover.sh routes');
    exec('sudo systemctl try-restart failover.service');
  }

  public static function applyFailover($type = "") {
    $eqLogic = eqLogic::byLogicalId('wifi', __CLASS__);
    if (is_object($eqLogic)) {
      if ($type == "") {
        $type = $eqLogic->getConfiguration('failover', 'activateFailover');
      } else {
        $eqLogic->setConfiguration('failover', $type);
        $eqLogic->save(true);
      }
    }
    $connectivity = '/etc/NetworkManager/conf.d/90-luna-failover.conf';
    if ($type == 'desactivateFailover') {
      // ExecStopPost restores the route metrics on both images.
      shell_exec('sudo systemctl disable --now failover.service');
      if (file_exists($connectivity)) {
        shell_exec('sudo rm -f ' . $connectivity);
        shell_exec('sudo nmcli general reload conf');
      }
    } elseif ($type == 'activateFailover') {
      // The failover script decides: no NetworkManager connectivity check.
      // A dedicated file, as sed cannot add a missing [connectivity] section.
      if (!file_exists($connectivity)) {
        shell_exec("printf '[connectivity]\\nenabled=false\\n' | sudo tee " . $connectivity . ' > /dev/null');
        shell_exec('sudo systemctl restart NetworkManager');
        shell_exec('nm-online -s -q -t 60');
      }
      // Started after NetworkManager, so its first check sees the real interfaces.
      shell_exec('sudo systemctl enable --now failover.service');
    } else {
      log::add(__CLASS__, 'warning', "Type inconnu pour failover : $type");
    }
    return true;
  }

  public static function applyCronRebootBox($schedule) {
    $eqLogic = eqLogic::byLogicalId('wifi', __CLASS__);
    if (is_object($eqLogic)) {
      $eqLogic->setConfiguration('cronRebootBox', $schedule);
      $eqLogic->save(true);
    }
    $cron = cron::byClassAndFunction('luna', "scheduleRebootBox");
    if (is_object($cron)) {
      $cron->remove();
    }
    $cron = new cron();
    $cron->setClass('luna');
    $cron->setFunction("scheduleRebootBox");
    $cron->setEnable(1);
    $cron->setSchedule($schedule);
    $cron->save();
  }

  public static function applySwapAvailable($size) {
    log::add(__CLASS__, 'info', 'Changement du swap : ' . $size);
    shell_exec("sudo swapoff /swapfile");
    shell_exec("sudo rm -f /swapfile");
    shell_exec("sudo fallocate -l {$size} /swapfile");
    shell_exec("sudo mkswap /swapfile");
    shell_exec("sudo chmod 0600 /swapfile");
    shell_exec("sudo swapon /swapfile");
  }


  public static function scheduleRebootBox() {
    log::add(__CLASS__, 'info', 'Redémarrage de la box programmé par le cron luna');
    jeedom::rebootSystem();
  }

  public static function gestionKernelPanic() {
    if (self::isNativeImage()) {
      return;
    }
    shell_exec("sudo sysctl kernel.hung_task_panic=1; sudo sysctl kernel.panic=5; grep -q '^kernel.hung_task_panic=1' /etc/sysctl.conf || echo 'kernel.hung_task_panic=1' | sudo tee -a /etc/sysctl.conf; grep -q '^kernel.panic=5' /etc/sysctl.conf || echo 'kernel.panic=5' | sudo tee -a /etc/sysctl.conf");
  }

  /* ----- FIN Advanced ----- */

  public function postSave() {
    $connect = $this->getCmd(null, 'connect');
    if (!is_object($connect)) {
      $connect = new lunaCmd();
      $connect->setLogicalId('connect');
      $connect->setIsVisible(1);
      $connect->setName(__('Connecter Wifi', __FILE__));
      $connect->setOrder(20);
    }
    $connect->setType('action');
    $connect->setSubType('other');
    $connect->setEqLogic_id($this->getId());
    $connect->save();

    // $connect = $this->getCmd(null, 'connect2');
    // if (!is_object($connect)) {
    //   $connect = new lunaCmd();
    //   $connect->setLogicalId('connect2');
    //   $connect->setIsVisible(1);
    //   $connect->setName(__('Connecter Wifi 2', __FILE__));
    //   $connect->setOrder(20);
    // }
    // $connect->setType('action');
    // $connect->setSubType('other');
    // $connect->setEqLogic_id($this->getId());
    // $connect->save();

    $disconnect = $this->getCmd(null, 'disconnect');
    if (!is_object($disconnect)) {
      $disconnect = new lunaCmd();
      $disconnect->setLogicalId('disconnect');
      $disconnect->setIsVisible(1);
      $disconnect->setName(__('Déconnecter Wifi', __FILE__));
      $disconnect->setOrder(21);
    }
    $disconnect->setType('action');
    $disconnect->setSubType('other');
    $disconnect->setEqLogic_id($this->getId());
    $disconnect->save();

    // $disconnect = $this->getCmd(null, 'disconnect2');
    // if (!is_object($disconnect)) {
    //   $disconnect = new lunaCmd();
    //   $disconnect->setLogicalId('disconnect2');
    //   $disconnect->setIsVisible(1);
    //   $disconnect->setName(__('Déconnecter Wifi 2', __FILE__));
    //   $disconnect->setOrder(21);
    // }
    // $disconnect->setType('action');
    // $disconnect->setSubType('other');
    // $disconnect->setEqLogic_id($this->getId());
    // $disconnect->save();

    $isconnect = $this->getCmd(null, 'isconnect');
    if (!is_object($isconnect)) {
      $isconnect = new lunaCmd();
      $isconnect->setName(__('Etat Wifi', __FILE__));
      $isconnect->setOrder(22);
    }
    $isconnect->setEqLogic_id($this->getId());
    $isconnect->setLogicalId('isconnect');
    $isconnect->setType('info');
    $isconnect->setSubType('binary');
    $isconnect->save();

    // $isconnect = $this->getCmd(null, 'isconnect2');
    // if (!is_object($isconnect)) {
    //   $isconnect = new lunaCmd();
    //   $isconnect->setName(__('Etat Wifi 2', __FILE__));
    //   $isconnect->setOrder(22);
    // }
    // $isconnect->setEqLogic_id($this->getId());
    // $isconnect->setLogicalId('isconnect2');
    // $isconnect->setType('info');
    // $isconnect->setSubType('binary');
    // $isconnect->save();

    $lanip = $this->getCmd(null, 'lanip');
    if (!is_object($lanip)) {
      $lanip = new lunaCmd();
      $lanip->setName(__('Lan IP', __FILE__));
      $lanip->setOrder(24);
    }
    $lanip->setEqLogic_id($this->getId());
    $lanip->setLogicalId('lanip');
    $lanip->setType('info');
    $lanip->setSubType('string');
    $lanip->save();

    $wifiip = $this->getCmd(null, 'wifiip');
    if (!is_object($wifiip)) {
      $wifiip = new lunaCmd();
      $wifiip->setName(__('Wifi IP', __FILE__));
      $wifiip->setOrder(25);
    }
    $wifiip->setEqLogic_id($this->getId());
    $wifiip->setLogicalId('wifiip');
    $wifiip->setType('info');
    $wifiip->setSubType('string');
    $wifiip->save();

    // $wifiip = $this->getCmd(null, 'wifiip2');
    // if (!is_object($wifiip)) {
    //   $wifiip = new lunaCmd();
    //   $wifiip->setName(__('Wifi 2 IP', __FILE__));
    //   $wifiip->setOrder(25);
    // }
    // $wifiip->setEqLogic_id($this->getId());
    // $wifiip->setLogicalId('wifiip2');
    // $wifiip->setType('info');
    // $wifiip->setSubType('string');
    // $wifiip->save();

    $ssid = $this->getCmd(null, 'ssid');
    if (!is_object($ssid)) {
      $ssid = new lunaCmd();
      $ssid->setName(__('SSID du wifi 1', __FILE__));
      $ssid->setOrder(26);
    }
    $ssid->setEqLogic_id($this->getId());
    $ssid->setLogicalId('ssid');
    $ssid->setType('info');
    $ssid->setSubType('string');
    $ssid->save();

    // $ssid = $this->getCmd(null, 'ssid2');
    // if (!is_object($ssid)) {
    //   $ssid = new lunaCmd();
    //   $ssid->setName(__('SSID du wifi 2', __FILE__));
    //   $ssid->setOrder(26);
    // }
    // $ssid->setEqLogic_id($this->getId());
    // $ssid->setLogicalId('ssid2');
    // $ssid->setType('info');
    // $ssid->setSubType('string');
    // $ssid->save();

    $refresh = $this->getCmd(null, 'refresh');
    if (!is_object($refresh)) {
      $refresh = new lunaCmd();
    }
    $refresh->setName(__('Rafraichir', __FILE__));
    $refresh->setLogicalId('refresh');
    $refresh->setEqLogic_id($this->getId());
    $refresh->setType('action');
    $refresh->setSubType('other');
    $refresh->save();

    $dsled = $this->getCmd(null, 'dsled');
    if (!is_object($dsled)) {
      $dsled = new lunaCmd();
      $dsled->setOrder(10);
    }
    $dsled->setName(__('Couleur Led', __FILE__));
    $dsled->setLogicalId('dsled');
    $dsled->setEqLogic_id($this->getId());
    $dsled->setType('action');
    $dsled->setSubType('select');
    $ringValues = 'g breathe|Vert Respiration;r breathe|Rouge Respiration;b breathe|Bleu Respiration;g blink_fast|Vert Clignotant Rapidement;r blink_fast|Rouge Clignotant Rapidement;b blink_fast|Bleu Clignotant Rapidement;g blink_slow|Vert Clignotant lent;r blink_slow|Rouge Clignotant lent;b blink_slow|Bleu Clignotant lent;g on|Vert On;r on|Rouge On;b on|Bleu On;off|Off';
    if (self::isNativeImage()) {
      // The power button sets the ring again in automatic mode.
      $ringValues = 'auto|Automatique (batterie);' . $ringValues;
    }
    $dsled->setConfiguration('listValue', $ringValues);
    $dsled->save();

    $battery = $this->getCmd(null, 'battery');
    if (!is_object($battery)) {
      $battery = new lunaCmd();
      $battery->setName(__('Battery', __FILE__));
      $battery->setOrder(2);
    }
    $battery->setEqLogic_id($this->getId());
    $battery->setLogicalId('battery');
    $battery->setType('info');
    $battery->setSubType('numeric');
    $battery->setUnite('%');
    $battery->save();

    $status = $this->getCmd(null, 'status');
    if (!is_object($status)) {
      $status = new lunaCmd();
      $status->setName(__('Status alimentation', __FILE__));
      $status->setOrder(1);
    }
    $status->setEqLogic_id($this->getId());
    $status->setLogicalId('status');
    $status->setType('info');
    $status->setSubType('string');
    $status->save();

    $tempCPU = $this->getCmd(null, 'tempCPU');
    if (!is_object($tempCPU)) {
      $tempCPU = new lunaCmd();
      $tempCPU->setName(__('Température CPU', __FILE__));
      $tempCPU->setUnite('°C');
      $tempCPU->setEqLogic_id($this->getId());
      $tempCPU->setLogicalId('tempCPU');
      $tempCPU->setType('info');
      $tempCPU->setSubType('numeric');
      $tempCPU->save();
    }

    $tempBattery = $this->getCmd(null, 'tempBattery');
    if (!is_object($tempBattery)) {
      $tempBattery = new lunaCmd();
      $tempBattery->setName(__('Température Batterie', __FILE__));
      $tempBattery->setOrder(1);
      $tempBattery->setUnite('°C');
    }
    $tempBattery->setEqLogic_id($this->getId());
    $tempBattery->setLogicalId('tempBattery');
    $tempBattery->setType('info');
    $tempBattery->setSubType('numeric');
    $tempBattery->save();

    $activationBattery = $this->getCmd(null, 'activationBattery');
    if (!is_object($activationBattery)) {
      $activationBattery = new lunaCmd();
      $activationBattery->setName(__('Batterie Activée', __FILE__));
      $activationBattery->setOrder(1);
    }
    $activationBattery->setName(__('Batterie Activée', __FILE__));
    $activationBattery->setEqLogic_id($this->getId());
    $activationBattery->setLogicalId('activationBattery');
    $activationBattery->setType('info');
    $activationBattery->setIsVisible(0);
    $activationBattery->setSubType('binary');
    $activationBattery->save();

    $onBattery = $this->getCmd(null, 'onBattery');
    if (!is_object($onBattery)) {
      $onBattery = new lunaCmd();
      $onBattery->setName(__('Allumer la batterie', __FILE__));
      $onBattery->setOrder(1);
    }
    $onBattery->setIsVisible(1);
    $onBattery->setEqLogic_id($this->getId());
    $onBattery->setLogicalId('onBattery');
    $onBattery->setType('action');
    $onBattery->setSubType('other');
    $arr = [];
    $arr['time'] = 'duration';
    $onBattery->setDisplay('parameters', $arr);
    $onBattery->setTemplate('dashboard', 'luna::ActivationBattery');
    $onBattery->setValue($activationBattery->getId());
    $onBattery->save();


    $offBattery = $this->getCmd(null, 'offBattery');
    if (!is_object($offBattery)) {
      $offBattery = new lunaCmd();
      $offBattery->setName(__('Eteindre la batterie', __FILE__));
      $offBattery->setOrder(1);
    }
    $offBattery->setIsVisible(1);
    $offBattery->setEqLogic_id($this->getId());
    $offBattery->setLogicalId('offBattery');
    $offBattery->setType('action');
    $offBattery->setSubType('other');
    $arr = [];
    $arr['time'] = 'duration';
    $offBattery->setDisplay('parameters', $arr);
    $offBattery->setTemplate('dashboard', 'luna::ActivationBattery');
    $offBattery->setValue($activationBattery->getId());
    $offBattery->save();
  }

  public function postAjax() {
  }
}

class lunaCmd extends cmd {

  public function execute($_options = array()) {
    if ($this->getType() == '') {
      return '';
    }
    /** @var luna */
    $eqLogic = $this->getEqlogic();
    $action = $this->getLogicalId();
    switch ($action) {
      case 'connect':
        luna::connectWifi(1);
        break;
      case 'disconnect':
        luna::disconnectWifi(1);
        break;
      // case 'connect2':
      //   luna::connectWifi(2);
      //   break;
      // case 'disconnect2':
      //   luna::disconnectWifi(2);
      //   break;
      case 'dsled':
        luna::dsLed($_options['select']);
        break;
      case 'onBattery':
        luna::onBattery();
        break;
      case 'offBattery':
        luna::offBattery();
        break;
      default:
        break;
    }
    luna::refreshStatus();
  }
  /*     * **********************Getteur Setteur*************************** */
}
