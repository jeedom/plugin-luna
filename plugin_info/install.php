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

require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';

// Equipment shared by the factory system and the Debian 13 image.
function luna_createEquipment($_message) {
	$eqLogic = luna::byLogicalId('wifi', 'luna');
	if (!is_object($eqLogic)) {
		message::add('luna', $_message);
		$eqLogic = new luna();
		$eqLogic->setLogicalId('wifi');
		$eqLogic->setCategory('multimedia', 1);
		$eqLogic->setName(__('Luna', __FILE__));
		$eqLogic->setEqType_name('luna');
		$eqLogic->setIsVisible(1);
		$eqLogic->setIsEnable(1);
		$eqLogic->save();
	}
	foreach (eqLogic::byType('luna') as $luna) {
		$luna->createArrayWidgets();
		$luna->save();
	}
}

function luna_install() {
	log::add('luna', 'debug', 'Lancement de l\'installation du plugin Luna');
	if (luna::isNativeImage()) {
		// The image already configures the system: no factory patch, no battery change.
		luna_createEquipment(__('Installation du module Luna', __FILE__));
		luna::installNative('install');
		luna::applyLogRotate();
		return;
	}
	exec('sudo chmod +x ' . __DIR__ . '/../resources/fix_debian_repo.sh');
	exec('sudo ' . __DIR__ . '/../resources/fix_debian_repo.sh');
	// Indéterminé tant que jeedomLTE n'a pas conclu (checkLunaLte ci-dessous ou onglet LTE)
	config::remove('isLte', 'luna');
	luna::patchLuna('install');
	$eqLogic = luna::byLogicalId('wifi', 'luna');
	if (!is_object($eqLogic)) {
		message::add('luna', __('Installation du module Luna', __FILE__));
		$eqLogic = new luna();
		$eqLogic->setLogicalId('wifi');
		$eqLogic->setCategory('multimedia', 1);
		$eqLogic->setName(__('Luna', __FILE__));
		$eqLogic->setEqType_name('luna');
		$eqLogic->setIsVisible(1);
		$eqLogic->setIsEnable(1);
		$eqLogic->save();
	} else {
		$cmdsToRemove = array('ssid2', 'isconnect2', 'connect2', 'disconnect2', 'wifiip2');
		foreach ($cmdsToRemove as $logical) {
			$cmd = $eqLogic->getCmd(null, $logical);
			if (is_object($cmd)) {
				$cmd->remove();
			}
		}
		$eqLogic->save(true);
	}
	foreach (eqLogic::byType('luna') as $luna) {
		$luna->createArrayWidgets();
		$luna->save();
	}
	luna::mountSD();
	luna::mountPersistent();
	luna::switchHost();
	luna::installLora();
	luna::onBattery();
	luna::startJeedomLTE(true);
	luna::checkLunaLte();
	luna::applyLogRotate();
	luna::gestionKernelPanic();
}

function luna_update() {
	// Retirer uniquement les anciennes alertes de la bêta.
	message::removeByPluginLogicalId('luna', 'securityUpdatesLate');
	message::removeByPluginLogicalId('luna', 'securityReboot');
	if (luna::isNativeImage()) {
		luna_createEquipment(__('Mise à jour du module Luna', __FILE__));
		luna::installNative('update');
		luna::applyLogRotate();
		return;
	}
	exec('sudo chmod +x ' . __DIR__ . '/../resources/fix_debian_repo.sh');
	exec('sudo ' . __DIR__ . '/../resources/fix_debian_repo.sh');
	$result = shell_exec('sudo test -f /boot/jeedomLTE && echo "exists" || echo "not exists"');
	if (trim($result) != "exists") {
		config::remove('isLte', 'luna');
	}
	luna::patchLuna('update');
	$eqLogic = luna::byLogicalId('wifi', 'luna');
	if (!is_object($eqLogic)) {
		message::add('luna', __('Mise à jour du module Luna', __FILE__));
		$eqLogic = new luna();
		$eqLogic->setLogicalId('wifi');
		$eqLogic->setCategory('multimedia', 1);
		$eqLogic->setName(__('Luna', __FILE__));
		$eqLogic->setEqType_name('luna');
		$eqLogic->setIsVisible(1);
		$eqLogic->setIsEnable(1);
		$eqLogic->save();
	} else {
		$cmdsToRemove = array('ssid2', 'isconnect2', 'connect2', 'disconnect2', 'wifiip2');
		foreach ($cmdsToRemove as $logical) {
			$cmd = $eqLogic->getCmd(null, $logical);
			if (is_object($cmd)) {
				$cmd->remove();
			}
		}
		$eqLogic->save(true);
	}
	foreach (eqLogic::byType('luna') as $luna) {
		$luna->save();
	}
	for ($i = 1; $i < 3; $i++) {
		if ($ssid = $eqLogic->getConfiguration('wifi' . $i . 'Ssid', null)) {
			$cleanSsid = luna::cleanSsid($ssid);
			if ($cleanSsid !== $ssid) {
				$ssid = $cleanSsid;
				$eqLogic->setConfiguration('wifi' . $i . 'Ssid', $ssid);
				$eqLogic->save(true);
			}
			log::add('luna', 'debug', 'Update wifi' . $i . 'Ssid : ' . $ssid);
			foreach (array_keys(luna::wifiProfiles($ssid)) as $uuid) {
				luna::keepWifiRetrying($uuid);
			}
			luna::repairWpa3Profiles($ssid);
		}
	}
	luna::mountSD();
	luna::mountPersistent();
	luna::switchHost();
	luna::installLora();
	luna::onBattery();
	luna::startJeedomLTE(true);
	luna::checkLunaLte();
	luna::applyFsreset();
	luna::applyLogRotate();
	luna::gestionKernelPanic();
}
