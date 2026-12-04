# MoreOrderz Capture for Android (THE BIG PLAN 2.5, 8.2d, owner 04-12 20:39) – version 3

The MoreOrderz agent stays on the screen: a small MO bubble over every app (Agent – a foreground service; "Display over other apps"), a new screenshot is noticed (Photos right) and a card asks "send it to MoreOrderz?"; copied words go in with a tap on MO (Android lets no app read the clipboard in the background); "MoreOrderz" in the text-selection menu and in Share (words and pictures). All open Go – a small window over the same screen with `<tool>/#/capture?mini=1` (bridge MoAndroid: close / open / pendingImage). Start = the setup screen (3 presses once); Boot brings the agent back after a restart. Target SDK 28 (built against platform 23 – newer calls by reflection).

Build (no Gradle; Ubuntu packages `android-sdk-platform-23 aapt dalvik-exchange zipalign apksigner` + a JDK):

    tools/android/build.sh https://app.moreorderz.com /path/outside/the/repo/keys

The signing key is made once in the keys folder given (never in this public repo). A later build signed with another key cannot update an installed copy – uninstall first, then install the new one.
