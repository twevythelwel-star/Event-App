/* ==========================================================================
   EVENTBITE THEME MANAGER
   - Preference stored in localStorage under "eventbite-theme"
     ("system" | "light" | "dark"); default is "system".
   - html[data-theme] always holds the RESOLVED theme ("light" | "dark") so
     CSS never has to re-evaluate prefers-color-scheme per component.
   - html[data-theme-pref] holds the raw preference for the toggle UI.
   - Updates <meta name="theme-color"> and notifies listeners on change.
   ========================================================================== */
(function () {
  'use strict';

  var STORAGE_KEY = 'eventbite-theme';
  var VALID_PREFS = ['system', 'light', 'dark'];
  var DARK_THEME_COLOR = '#07111F';
  var LIGHT_THEME_COLOR = '#F4F6FA';

  var mediaQuery = window.matchMedia('(prefers-color-scheme: light)');

  function readPreference() {
    try {
      var stored = window.localStorage.getItem(STORAGE_KEY);
      if (VALID_PREFS.indexOf(stored) !== -1) {
        return stored;
      }
    } catch (err) {
      /* storage unavailable (private mode etc.) — fall through to system */
    }
    return 'system';
  }

  function resolve(pref) {
    if (pref === 'light' || pref === 'dark') {
      return pref;
    }
    return mediaQuery.matches ? 'light' : 'dark';
  }

  function applyTheme(pref, animate) {
    var resolved = resolve(pref);
    var root = document.documentElement;

    if (animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      root.classList.add('theme-transitioning');
      // Remove after the transition window so future renders are instant.
      window.setTimeout(function () {
        root.classList.remove('theme-transitioning');
      }, 320);
    }

    root.setAttribute('data-theme', resolved);
    root.setAttribute('data-theme-pref', pref);
    root.style.colorScheme = resolved;

    var meta = document.querySelector('meta[name="theme-color"]');
    if (meta) {
      meta.setAttribute('content', resolved === 'light' ? LIGHT_THEME_COLOR : DARK_THEME_COLOR);
    }

    document.dispatchEvent(new CustomEvent('eventbite:themechange', {
      detail: { preference: pref, resolved: resolved }
    }));
  }

  function setPreference(pref) {
    if (VALID_PREFS.indexOf(pref) === -1) {
      return;
    }
    try {
      window.localStorage.setItem(STORAGE_KEY, pref);
    } catch (err) {
      /* non-fatal: theme still applies for this page view */
    }
    applyTheme(pref, true);
    syncToggles();
  }

  function getState() {
    return {
      preference: readPreference(),
      resolved: resolve(readPreference())
    };
  }

  /* Keep every [data-theme-toggle] control in sync with the stored pref. */
  function syncToggles() {
    var pref = readPreference();
    var resolved = resolve(pref);
    var toggles = document.querySelectorAll('[data-theme-toggle]');

    toggles.forEach(function (toggle) {
      var options = toggle.querySelectorAll('[data-theme-option]');
      options.forEach(function (option) {
        var value = option.getAttribute('data-theme-option');
        var active = value === pref;
        option.classList.toggle('is-active', active);
        option.setAttribute('aria-checked', active ? 'true' : 'false');
        if (option.hasAttribute('role')) {
          option.setAttribute('aria-pressed', active ? 'true' : 'false');
        }
      });

      // Icon variant: reflect the resolved theme.
      toggle.querySelectorAll('[data-theme-icon-for]').forEach(function (icon) {
        icon.hidden = icon.getAttribute('data-theme-icon-for') !== resolved;
      });
    });
  }

  /* Delegated clicks: any element with data-theme-set applies that pref. */
  document.addEventListener('click', function (event) {
    var setter = event.target.closest('[data-theme-set]');
    if (!setter) {
      return;
    }
    var pref = setter.getAttribute('data-theme-set');
    if (pref === 'toggle') {
      // Quick toggle used by compact header buttons: flip light <-> dark,
      // dropping an explicit "system" preference to the opposite side.
      var current = resolve(readPreference());
      pref = current === 'light' ? 'dark' : 'light';
    }
    setPreference(pref);
  });

  // OS-level changes only matter while the user follows the system.
  if (typeof mediaQuery.addEventListener === 'function') {
    mediaQuery.addEventListener('change', function () {
      if (readPreference() === 'system') {
        applyTheme('system', true);
        syncToggles();
      }
    });
  } else if (typeof mediaQuery.addListener === 'function') {
    mediaQuery.addListener(function () {
      if (readPreference() === 'system') {
        applyTheme('system', true);
        syncToggles();
      }
    });
  }

  // First paint already happened via the inline head script; re-assert the
  // resolved state once the full module is loaded, then sync controls.
  applyTheme(readPreference(), false);
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', syncToggles);
  } else {
    syncToggles();
  }

  window.EventBiteTheme = {
    get: getState,
    set: setPreference,
    STORAGE_KEY: STORAGE_KEY
  };
})();
