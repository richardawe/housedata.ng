/*
 * Redesign R1: the "Sign in" link in the shared top navigation bar, on the
 * homepage only. Every other page links to /?signin=1, which lands here.
 *
 * It drives the homepage's existing account controls rather than its own
 * copy of the sign-in logic, so app.js is unchanged:
 *   - a click opens the existing sign-in dialog (by clicking the existing
 *     "Sign in" button), or, when signed in, moves focus to the existing
 *     "Saved" button;
 *   - /?signin=1 opens the same dialog once app.js has checked the session,
 *     unless the visitor is already signed in;
 *   - the link reads "Signed in" while the existing controls show the
 *     signed-in state.
 */
(function () {
  "use strict";

  var link = document.getElementById("hd-signin");
  var signinBtn = document.getElementById("account-signin-btn");
  var signedInBox = document.getElementById("account-signed-in");
  var loginModal = document.getElementById("modal-login");
  if (!link || !signinBtn || !signedInBox || !loginModal) return;

  var params = new URLSearchParams(window.location.search);
  var wantsSignin = params.get("signin") === "1";
  var sessionKnown = false;
  var pendingOpen = false;

  function isSignedIn() {
    return signinBtn.hidden && !signedInBox.hidden;
  }

  function openDialog() {
    signinBtn.click();
    // app.js registers its click handlers only after the estates load; if
    // that has not happened yet the dialog is still closed, so try again
    // once the session check finishes.
    if (loginModal.hidden) pendingOpen = true;
  }

  function dropSigninParam() {
    if (!wantsSignin || !window.history || !window.history.replaceState) return;
    params.delete("signin");
    var query = params.toString();
    window.history.replaceState(null, "", window.location.pathname + (query ? "?" + query : "") + window.location.hash);
    wantsSignin = false;
  }

  function sync() {
    var signedIn = isSignedIn();
    link.textContent = signedIn ? "Signed in" : "Sign in";
    link.classList.toggle("is-signed-in", signedIn);
    if (signedIn) link.setAttribute("href", "/");
    else link.setAttribute("href", "/?signin=1");
  }

  // app.js's updateAccountUI() sets the hidden state of both controls each
  // time it learns the session, so any change there means it is known.
  var observer = new MutationObserver(function () {
    sync();
    if (sessionKnown) return;
    sessionKnown = true;
    if ((wantsSignin || pendingOpen) && !isSignedIn()) {
      pendingOpen = false;
      signinBtn.click();
    }
    dropSigninParam();
  });
  observer.observe(signinBtn, { attributes: true, attributeFilter: ["hidden"] });
  observer.observe(signedInBox, { attributes: true, attributeFilter: ["hidden"] });

  link.addEventListener("click", function (e) {
    e.preventDefault();
    if (isSignedIn()) {
      var saved = document.getElementById("bookmarked-filter-btn");
      if (saved) saved.focus();
      return;
    }
    openDialog();
  });

  sync();
})();
