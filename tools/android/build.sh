#!/bin/sh
# MoreOrderz Capture for Android – built without Gradle from the Ubuntu packages android-sdk-platform-23, aapt, dalvik-exchange, zipalign, apksigner.
# usage: tools/android/build.sh https://app.moreorderz.com  [keystore dir, kept OUTSIDE the repo]
set -e
BASE="${1:?the tool address, e.g. https://app.moreorderz.com}"; KEYS="${2:-$HOME/.moreorderz-android}"; HERE="$(cd "$(dirname "$0")" && pwd)"
JAR=/usr/lib/android-sdk/platforms/android-23/android.jar; W="$(mktemp -d)"
cp -r "$HERE/res" "$W/res"; sed -i "s|__BASE__|$BASE|;s|__MYTOOL__|${MYTOOL:-https://mytool.vartleaves.com}|" "$W/res/values/strings.xml"
mkdir -p "$W/gen" "$W/classes" "$W/stubs"; A=""; [ -d "$HERE/assets" ] && A="-A $HERE/assets"; [ -d "$HERE/stubs" ] && javac --release 8 -nowarn -classpath "$JAR" -d "$W/stubs" $(find "$HERE/stubs" -name '*.java') 2>/dev/null
aapt package -f -m -J "$W/gen" -M "$HERE/AndroidManifest.xml" -S "$W/res" -I "$JAR"
javac --release 8 -nowarn -classpath "$JAR:$W/stubs" -d "$W/classes" "$W/gen/com/moreorderz/capture/R.java" "$HERE"/src/com/moreorderz/capture/*.java 2>&1 | grep -v "^warning\|^Note" || true
dalvik-exchange --dex --output="$W/classes.dex" "$W/classes"
aapt package -f -M "$HERE/AndroidManifest.xml" -S "$W/res" $A -I "$JAR" -F "$W/app.unsigned.apk"
( cd "$W" && aapt add app.unsigned.apk classes.dex >/dev/null )
zipalign -f 4 "$W/app.unsigned.apk" "$W/app.aligned.apk"
mkdir -p "$KEYS"; [ -f "$KEYS/release.jks" ] || keytool -genkeypair -keystore "$KEYS/release.jks" -storepass "$(cat "$KEYS/pass" 2>/dev/null || (head -c 18 /dev/urandom | base64 | tr -dc A-Za-z0-9 > "$KEYS/pass"; cat "$KEYS/pass"))" -alias moreorderz -keyalg RSA -keysize 3072 -validity 10000 -dname "CN=MoreOrderz Capture" >/dev/null 2>&1
apksigner sign --ks "$KEYS/release.jks" --ks-pass "file:$KEYS/pass" --ks-key-alias moreorderz --out "$HERE/MoreOrderzCapture.apk" "$W/app.aligned.apk"
apksigner verify "$HERE/MoreOrderzCapture.apk" && echo "built: $HERE/MoreOrderzCapture.apk"
rm -rf "$W"
