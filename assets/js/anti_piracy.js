/**
 * VLSI LMS : Custom Chrome and Browser Anti-Piracy and Content Protection Engine
 * Protects video lectures against screen recording, capture tools, and DOM tampering.
 * Fully self-contained with gentle pause on extended backgrounding and fail-closed state.
 */

(function (window, document) {
  'use strict';

  // 1. Snapshot Core Native Functions
  const _origFetch = window.fetch ? window.fetch.bind(window) : null;
  const _origSendBeacon = navigator.sendBeacon ? navigator.sendBeacon.bind(navigator) : null;
  const _origSetTimeout = window.setTimeout.bind(window);
  const _origClearTimeout = window.clearTimeout.bind(window);
  const _origSetInterval = window.setInterval.bind(window);

  // 2. Configuration State
  const config = {
    videoId: 0,
    studentEmail: '',
    clientIp: '',
    csrfToken: '',
    maxViolations: 5,
    hiddenPauseSeconds: 60
  };

  let violationCount = 0;
  let isBlackedOut = false;
  let hiddenTimer = null;
  let videoEl = null;
  let containerEl = null;
  let overlayEl = null;
  let watermarkEl = null;

  // 3. Dispatch Security Incident Beacon to Backend
  function sendSecurityEvent(type, details) {
    const payload = JSON.stringify({
      video_id: config.videoId,
      violation_type: type,
      details: details || '',
      csrf_token: config.csrfToken
    });

    if (_origSendBeacon) {
      const blob = new Blob([payload], { type: 'application/json' });
      _origSendBeacon('/api/security_violation.php', blob);
    } else if (_origFetch) {
      _origFetch('/api/security_violation.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': config.csrfToken
        },
        body: payload,
        credentials: 'same-origin',
        keepalive: true
      }).catch(function () {});
    }
  }

  // 4. Overwrite Clipboard to Neutralize Screenshot Buffers
  function purgeClipboard() {
    try {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText('VLSI Insights Course Content is Protected. Screen capture is prohibited.').catch(function () {});
      }
    } catch (e) {}
  }

  // 5. Activate Screen Blackout
  function triggerBlackout(reason, severity) {
    isBlackedOut = true;

    // Freeze video playback
    if (videoEl && !videoEl.paused) {
      try {
        videoEl.pause();
      } catch (e) {}
    }

    // Display blackout overlay
    if (overlayEl) {
      overlayEl.style.display = 'flex';
      const reasonEl = overlayEl.querySelector('.sec-reason-text');
      if (reasonEl) {
        reasonEl.textContent = reason;
      }
    }

    purgeClipboard();

    violationCount++;
    sendSecurityEvent(severity || 'security_warning', reason);
  }

  // 6. Restore Playback when Security Conditions Clear
  function releaseBlackout() {
    isBlackedOut = false;
    if (overlayEl) {
      overlayEl.style.display = 'none';
    }
  }

  // 7. Hook Screen Capture and Recording APIs (getDisplayMedia)
  function trapScreenCaptureApis() {
    if (navigator.mediaDevices && navigator.mediaDevices.getDisplayMedia) {
      navigator.mediaDevices.getDisplayMedia = function () {
        triggerBlackout('Screen recording or screen share attempt was intercepted.', 'screen_share_attempt');
        return Promise.reject(new DOMException('Screen capture is prohibited by policy.', 'NotAllowedError'));
      };
    }
  }

  // 8. Hotkey Interception
  function setupKeyboardGuards() {
    window.addEventListener('keydown', function (e) {
      // Developer Tools shortcuts: F12, Ctrl+Shift+I, Ctrl+Shift+J, Ctrl+Shift+C, Ctrl+U, Ctrl+S
      if (e.key === 'F12' ||
          (e.ctrlKey && e.shiftKey && (e.key === 'I' || e.key === 'i' || e.key === 'J' || e.key === 'j' || e.key === 'C' || e.key === 'c')) ||
          (e.ctrlKey && (e.key === 'u' || e.key === 'U' || e.key === 's' || e.key === 'S'))) {
        e.preventDefault();
        triggerBlackout('Developer tools shortcuts are disabled.', 'devtools_opened');
        return false;
      }
    }, true);
  }

  // 9. Right-Click Context Menu Prevention
  function setupContextMenuGuards() {
    if (containerEl) {
      containerEl.addEventListener('contextmenu', function (e) {
        e.preventDefault();
        return false;
      });
    }
  }

  // 10. Focus and Tab Visibility Guards
  function setupFocusGuards() {
    // Release blackout when window regains focus
    window.addEventListener('focus', function () {
      if (isBlackedOut) {
        releaseBlackout();
      }
      if (hiddenTimer) {
        _origClearTimeout(hiddenTimer);
        hiddenTimer = null;
      }
    });

    document.addEventListener('visibilitychange', function () {
      if (document.hidden) {
        // Respect hidden_pause_seconds before pausing
        const delayMs = (config.hiddenPauseSeconds || 60) * 1000;
        hiddenTimer = _origSetTimeout(function () {
          if (videoEl && !videoEl.paused) {
            try { videoEl.pause(); } catch (e) {}
          }
        }, delayMs);
      } else {
        if (hiddenTimer) {
          _origClearTimeout(hiddenTimer);
          hiddenTimer = null;
        }
        if (isBlackedOut) {
          releaseBlackout();
        }
      }
    });
  }

  // Fullscreen Container Sync Guard
  function setupFullscreenGuards() {
    document.addEventListener('fullscreenchange', function () {
      if (document.fullscreenElement === videoEl && containerEl) {
        document.exitFullscreen().then(function () {
          if (containerEl.requestFullscreen) {
            containerEl.requestFullscreen();
          }
        }).catch(function () {});
      }
    });
  }

  // 11. DOM MutationObserver Tamper Defense
  function setupMutationDefense() {
    if (!window.MutationObserver) return;

    const observer = new MutationObserver(function (mutations) {
      for (let i = 0; i < mutations.length; i++) {
        const m = mutations[i];

        // Check if watermark or overlay was removed
        if (m.removedNodes && m.removedNodes.length > 0) {
          for (let j = 0; j < m.removedNodes.length; j++) {
            const node = m.removedNodes[j];
            if (node === overlayEl || node === watermarkEl) {
              triggerBlackout('Security display component was removed.', 'dom_tampering');
              if (videoEl) videoEl.src = '';
              return;
            }
          }
        }

        // Check if inline style was altered to hide security components
        if (m.type === 'attributes' && m.attributeName === 'style') {
          const target = m.target;
          if (target === watermarkEl) {
            const style = window.getComputedStyle(target);
            if (style.display === 'none' || style.visibility === 'hidden' || parseFloat(style.opacity) < 0.1) {
              triggerBlackout('Watermark component styling was altered.', 'dom_tampering');
              if (videoEl) videoEl.src = '';
              return;
            }
          }
        }
      }
    });

    if (containerEl) {
      observer.observe(containerEl, {
        attributes: true,
        childList: true,
        subtree: true,
        attributeFilter: ['style', 'class', 'hidden']
      });
    }
  }

  // 12. Public Initializer
  window.VLSI_AntiPiracy = {
    init: function (opts) {
      config.videoId = opts.videoId || 0;
      config.studentEmail = opts.studentEmail || 'Student';
      config.clientIp = opts.clientIp || '';
      config.csrfToken = opts.csrfToken || '';
      config.hiddenPauseSeconds = opts.hiddenPauseSeconds || 60;

      videoEl = document.getElementById(opts.videoElementId || 'lmsVideo');
      containerEl = document.getElementById(opts.containerElementId || 'playerContainer');
      overlayEl = document.getElementById(opts.overlayElementId || 'securityBlackoutOverlay');
      watermarkEl = document.getElementById(opts.watermarkElementId || 'watermark');

      trapScreenCaptureApis();
      setupKeyboardGuards();
      setupContextMenuGuards();
      setupFocusGuards();
      setupFullscreenGuards();
      setupMutationDefense();
    },
    release: releaseBlackout,
    destroy: function () {
      if (hiddenTimer) _origClearTimeout(hiddenTimer);
    }
  };

})(window, document);
