# MoreOrderz Capture for Android (THE BIG PLAN 2.5)

"MoreOrderz" in the phone's text-selection menu (PROCESS_TEXT) and in Share (text): it opens `<tool>/#/capture?text=…` in the phone app / browser, where the person is already connected (2.0). No permission.

Build (no Gradle; Ubuntu packages `android-sdk-platform-23 aapt dalvik-exchange zipalign apksigner` + a JDK):

    tools/android/build.sh https://app.moreorderz.com /path/outside/the/repo/keys

The signing key is made once in the keys folder given (never in this public repo). A later build signed with another key cannot update an installed copy – uninstall first, then install the new one.
