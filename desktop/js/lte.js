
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


$('#bt_saveLTE').off('click').on('click', function(event) {
  event.preventDefault();
  jeedom.eqLogic.save({
    type: 'luna',
    eqLogics: $("#ltePanel").getValues('.eqLogicAttr'),
    error: function(error) {
      $('#div_alert').showAlert({message: error.message, level: 'danger'});
    },
    success: function() {
      $.ajax({
        type: "POST",
        url: "plugins/luna/core/ajax/luna.ajax.php",
        data: {
          action: "configjsonlte"
        },
        dataType: 'json',
        error: function(request, status, error) {
          handleAjaxError(request, status, error);
        },
        success: function(data) {
          if (data.state != 'ok') {
            $('#div_alert').showAlert({ message: data.result, level: 'danger' });
            return;
          }
          location.reload();
        }
      });
    }
    })
  })

  $('#bt_changePortSms').off('click').on('click', function() {
    $.ajax({
      type: "POST",
      url: "plugins/luna/core/ajax/luna.ajax.php",
      data: {
        action: "configurationPortSms"
      },
      dataType: 'json',
      error: function(request, status, error) {
        handleAjaxError(request, status, error);
      },
      success: function() {
          $('#div_alert').showAlert({
            message: 'Changement du port SMS',
            level: 'success'
          });
          location.reload();
      }
    });
  })

  $('#bt_scanLTE').off('click').on('click', function() {
    console.log('scanLTE');
    $.ajax({
      type: "POST", 
      url: "plugins/luna/core/ajax/luna.ajax.php", 
      data: {
        action: "scanLTE"
      },
      dataType: 'json',
      async: true,
      global: false,
      error: function(request, status, error) {
        handleAjaxError(request, status, error)
      },
      success: function(data) {
        if (data.state != 'ok') {
          return
        }
      }
    })
  })

  document.getElementById('bt_saveUnlockSim')?.addEventListener('click', function() {
    if (window.intervalAlertSim) {
      clearInterval(window.intervalAlertSim);
    }
    window.intervalAlertSim = setInterval(function() {
      $('#div_alert').showAlert({ message: '{{Déblocage de la carte SIM en cours}}...', level: 'success' });
    }, 5000);
    var intervalSIM = setInterval(function() {
      $.showLoading();
    }, 1000);
    var pin = document.getElementById('ltePin').value;
    domUtils.ajax({
      type: "POST",
      url: "plugins/luna/core/ajax/luna.ajax.php",
      data: {
        action: 'unlockSim',
        pin: pin
      },
      dataType: 'json',
      error: function(request, status, error) {
        handleAjaxError(request, status, error);
      },
      success: function(data) {
        if (data.state != 'ok') {
          $('#div_alert').showAlert({ message: data.result, level: 'danger' });
        } else {
            clearInterval(window.intervalAlertSim);
            clearInterval(intervalSIM); 
            $.hideLoading();
            location.reload();
        }
      }
    });
  });

// L'onglet est rendu au chargement du plugin, parfois avant que ModemManager voie le modem.
function lunaWatchModem() {
  const status = document.getElementById('lteModemStatus')
  if (!status) return

  const tab = document.getElementById('LTEtab')
  const start = document.getElementById('bt_startJeedomLTE')
  const retry = document.getElementById('bt_checkJeedomLTE')
  const visible = () => tab.isConnected && tab.classList.contains('active')
  let timer
  let pending = false

  function show(message, level, button) {
    status.textContent = message
    status.className = 'alert alert-' + level
    start.classList.toggle('hidden', button !== start)
    retry.classList.toggle('hidden', button !== retry)
  }

  function check(deadline, action = 'lteModemStatus') {
    if (!visible() || pending) return
    pending = true
    $.ajax({
      type: 'POST',
      url: 'plugins/luna/core/ajax/luna.ajax.php',
      data: { action },
      dataType: 'json',
      global: false,
      timeout: 10000,
      success: function(data) {
        pending = false
        if (!visible()) return
        if (data.state !== 'ok') {
          show(data.result, 'warning', retry)
        } else if (data.result === 'ready') {
          if (window.jeeFrontEnd?.modifyWithoutSave || window.modifyWithoutSave) {
            show('{{Modem détecté. Sauvegardez vos modifications avant de recharger la page.}}', 'info', retry)
          } else {
            location.reload()
          }
        } else if (['inactive', 'failed'].includes(data.result)) {
          show('{{Le service du modem LTE est arrêté.}}', 'warning', start)
        } else if (!['active', 'activating', 'reloading', 'deactivating'].includes(data.result)) {
          show('{{Impossible de vérifier l’état du service LTE.}}', 'warning', retry)
        } else if (Date.now() >= deadline) {
          show('{{Le modem reste indisponible. Consultez le journal jeedomLTE.}}', 'warning', retry)
        } else {
          show('{{Initialisation du modem en cours…}}', 'info')
          timer = setTimeout(() => check(deadline), 5000)
        }
      },
      error: function() {
        pending = false
        if (visible()) show('{{Impossible de vérifier l’état du modem.}}', 'warning', retry)
      }
    })
  }

  function refresh() {
    clearTimeout(timer)
    if (!visible() || pending) return
    show('{{Vérification de l’état du modem…}}', 'info')
    check(Date.now() + 120000)
  }

  start.addEventListener('click', function() {
    show('{{Activation du modem en cours…}}', 'info')
    check(Date.now() + 120000, 'startJeedomLTE')
  })
  retry.addEventListener('click', refresh)
  new MutationObserver(refresh).observe(tab, { attributes: true, attributeFilter: ['class'] })
  refresh()
}

lunaWatchModem()

// Détection LTE : detectLte relance jeedomLTE et répond aussitôt, puis on interroge
// lteDetectionStatus toutes les 5 s (requêtes courtes, compatibles avec un accès distant).
var LTE_DETECT_POLL_MS = 5000
var LTE_DETECT_MAX_MS = 480000

function lunaLteDetectEnd(_level, _message) {
  clearInterval(window.lunaLteDetectTimer)
  window.lunaLteDetectTimer = null
  $.hideLoading()
  if (_message) {
    $('#div_alert').showAlert({ message: _message, level: _level })
  }
}

function lunaLteDetectPoll(_start) {
  domUtils.ajax({
    type: "POST",
    url: "plugins/luna/core/ajax/luna.ajax.php",
    data: {
      action: "lteDetectionStatus"
    },
    dataType: 'json',
    global: false,
    error: function() {
      // Erreur passagère (réseau, proxy) : on réessaie au prochain passage
    },
    success: function(data) {
      if (!window.lunaLteDetectTimer) {
        return
      }
      if (data.state == 'ok' && (data.result == 'LTE' || data.result == 'NOLTE')) {
        lunaLteDetectEnd()
        location.reload()
      } else if (Date.now() - _start > LTE_DETECT_MAX_MS) {
        lunaLteDetectEnd('warning', '{{La détection du module LTE n\'a pas abouti, réessayez.}}')
      }
    }
  })
}

document.getElementById('bt_detectLte')?.addEventListener('click', function() {
  if (window.lunaLteDetectTimer) {
    return
  }
  window.lunaLteDetectTimer = -1 // verrou pendant l'appel à detectLte
  $.showLoading()
  domUtils.ajax({
    type: "POST",
    url: "plugins/luna/core/ajax/luna.ajax.php",
    data: {
      action: "detectLte"
    },
    dataType: 'json',
    error: function(request, status, error) {
      window.lunaLteDetectTimer = null
      $.hideLoading()
      handleAjaxError(request, status, error)
    },
    success: function(data) {
      if (data.state != 'ok') {
        window.lunaLteDetectTimer = null
        $.hideLoading()
        $('#div_alert').showAlert({ message: data.result, level: 'danger' })
        return
      }
      $('#div_alert').showAlert({ message: '{{Détection du module LTE en cours, cela peut prendre jusqu\'à 6 minutes}}...', level: 'success' })
      var start = Date.now()
      window.lunaLteDetectTimer = setInterval(function() {
        $.showLoading()
        lunaLteDetectPoll(start)
      }, LTE_DETECT_POLL_MS)
    }
  })
})
