/*
 * Redesign R1/R2: /estates?signin=1 opens the estate map's existing
 * sign-in dialog. The shared header has no "Sign in" item (it follows the
 * SiteHeader mockup), so other pages send visitors to /?signin=1, which
 * the homepage redirects here.
 *
 * R5: /estates?login=error (where a failed or expired sign-in link now
 * ends, via api/auth.php or the homepage's /?login=error redirect) opens
 * the same dialog with a short note in its existing status line.
 *
 * It drives the map page's existing account controls rather than its own
 * copy of the sign-in logic, so app.js is unchanged in this respect: once
 * app.js has checked the session it clicks the existing "Sign in" button,
 * unless the visitor is already signed in, then drops ?signin=1 or
 * ?login=error from the address so a reload does not reopen the dialog.
 */
(function () {
  "use strict";

  var LOGIN_ERROR_TEXT = "That sign-in link has expired or was already used. Enter your email to get a new one.";

  var signinBtn = document.getElementById("account-signin-btn");
  var signedInBox = document.getElementById("account-signed-in");
  var loginModal = document.getElementById("modal-login");
  if (!signinBtn || !signedInBox || !loginModal) return;

  var params = new URLSearchParams(window.location.search);
  var wantsSignin = params.get("signin") === "1";
  var loginError = params.get("login") === "error";
  if (!wantsSignin && !loginError) return;

  var done = false;

  function isSignedIn() {
    return signinBtn.hidden && !signedInBox.hidden;
  }

  function dropParams() {
    if (!window.history || !window.history.replaceState) return;
    if (wantsSignin) params.delete("signin");
    if (loginError) params.delete("login");
    var query = params.toString();
    window.history.replaceState(null, "", window.location.pathname + (query ? "?" + query : "") + window.location.hash);
  }

  function showLoginError() {
    var status = document.getElementById("login-status");
    if (!status) return;
    status.textContent = LOGIN_ERROR_TEXT;
    status.hidden = false;
  }

  // app.js's updateAccountUI() sets the hidden state of both controls each
  // time it learns the session, so the first change means it is known (and
  // its click handlers, registered after the estates load, are in place).
  var observer = new MutationObserver(function () {
    if (done) return;
    done = true;
    observer.disconnect();
    if (!isSignedIn()) {
      signinBtn.click();
      if (loginError) showLoginError();
    }
    dropParams();
  });
  observer.observe(signinBtn, { attributes: true, attributeFilter: ["hidden"] });
  observer.observe(signedInBox, { attributes: true, attributeFilter: ["hidden"] });
})();
