/*
 * Redesign R1/R2: /estates?signin=1 opens the estate map's existing
 * sign-in dialog. The shared header has no "Sign in" item (it follows the
 * SiteHeader mockup), so other pages send visitors to /?signin=1, which
 * the homepage redirects here.
 *
 * It drives the map page's existing account controls rather than its own
 * copy of the sign-in logic, so app.js is unchanged in this respect: once
 * app.js has checked the session it clicks the existing "Sign in" button,
 * unless the visitor is already signed in, then drops ?signin=1 from the
 * address so a reload does not reopen the dialog.
 */
(function () {
  "use strict";

  var signinBtn = document.getElementById("account-signin-btn");
  var signedInBox = document.getElementById("account-signed-in");
  var loginModal = document.getElementById("modal-login");
  if (!signinBtn || !signedInBox || !loginModal) return;

  var params = new URLSearchParams(window.location.search);
  if (params.get("signin") !== "1") return;

  var done = false;

  function isSignedIn() {
    return signinBtn.hidden && !signedInBox.hidden;
  }

  function dropSigninParam() {
    if (!window.history || !window.history.replaceState) return;
    params.delete("signin");
    var query = params.toString();
    window.history.replaceState(null, "", window.location.pathname + (query ? "?" + query : "") + window.location.hash);
  }

  // app.js's updateAccountUI() sets the hidden state of both controls each
  // time it learns the session, so the first change means it is known (and
  // its click handlers, registered after the estates load, are in place).
  var observer = new MutationObserver(function () {
    if (done) return;
    done = true;
    observer.disconnect();
    if (!isSignedIn()) signinBtn.click();
    dropSigninParam();
  });
  observer.observe(signinBtn, { attributes: true, attributeFilter: ["hidden"] });
  observer.observe(signedInBox, { attributes: true, attributeFilter: ["hidden"] });
})();
