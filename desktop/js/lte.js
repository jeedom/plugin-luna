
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
  

  document.getElementById('bt_startJeedomLTE')?.addEventListener('click', function() {
    if (window.intervalAlertModem) {
      clearInterval(window.intervalAlertModem);
    }
    window.intervalAlertModem = setInterval(function() {
      $('#div_alert').showAlert({ message: '{{Activation du modem en cours}}...', level: 'success' });
    }, 5000);
    var intervalModem = setInterval(function() {
      $.showLoading();
    }, 1000);
    domUtils.ajax({
      type: "POST",
      url: "plugins/luna/core/ajax/luna.ajax.php",
      data: {
        action: "startJeedomLTE"
      },
      dataType: 'json',
      error: function(request, status, error) {
        handleAjaxError(request, status, error);
      },

      success: function(data) {
        if (data.state != 'ok') {
          $('#div_alert').showAlert({ message: data.result, level: 'danger' });
        } else {
            clearInterval(window.intervalAlertModem);
            clearInterval(intervalModem); 
            $.hideLoading();
            location.reload();
        }
      }
    });
  });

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
