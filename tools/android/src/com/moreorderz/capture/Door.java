package com.moreorderz.capture;

import android.content.Context;
import java.io.BufferedInputStream;
import java.io.File;
import java.io.FileInputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;

/**
 * Owner 24-12 18:17: the agent talks to the tool by itself through the device door (/api/device/…) with the phone's own key. The key comes once from the
 * small window where he is signed in (Go.Bridge), stays on this phone only, and is switched off in the tool (Setup › My devices). It can ask "anything for me
 * now?" and hand in a paper he said yes to – nothing else.
 */
final class Door {
    static String key(Context c) { return c.getSharedPreferences("mo", 0).getString("door", ""); }
    static boolean open(Context c) { return key(c).startsWith("mod_"); }
    static String who(Context c) { return c.getSharedPreferences("mo", 0).getString("door_who", ""); }
    static void set(Context c, String key, String who) { c.getSharedPreferences("mo", 0).edit().putString("door", key == null ? "" : key).putString("door_who", who == null ? "" : who).apply(); }

    private static HttpURLConnection to(Context c, String path) throws Exception {
        HttpURLConnection h = (HttpURLConnection) new URL(path.startsWith("http") ? path : c.getString(R.string.base_url) + path).openConnection();
        h.setConnectTimeout(10000); h.setReadTimeout(60000); h.setRequestProperty("Accept", "application/json"); h.setRequestProperty("Authorization", "Device " + key(c)); return h;
    }
    private static String read(HttpURLConnection h) throws Exception {
        int code = h.getResponseCode(); InputStream in = code < 400 ? h.getInputStream() : h.getErrorStream(); String s = "";
        if (in != null) { java.util.Scanner sc = new java.util.Scanner(in, "UTF-8").useDelimiter("\\A"); s = sc.hasNext() ? sc.next() : ""; sc.close(); }
        h.disconnect(); if (code == 401) throw new SecurityException("401"); if (code >= 400) throw new RuntimeException(code + " " + (s.length() > 160 ? s.substring(0, 160) : s)); return s;
    }

    static String get(Context c, String path) throws Exception { return read(to(c, path)); }

    /** A button of a message: its own one-time address, no key needed. */
    static String press(Context c, String url) throws Exception {
        if (!url.startsWith(c.getString(R.string.base_url))) throw new SecurityException("address");
        HttpURLConnection h = to(c, url); h.setRequestMethod("POST"); h.setDoOutput(true); h.setFixedLengthStreamingMode(0); h.getOutputStream().close(); return read(h);
    }

    /** The host turns a paper away (403) when its NAME holds ' " ; or = – they go as look-alikes, the paper itself is not touched (owner 24-12 23:25). */
    static String safe(String n) { return n.replace('\'', '\u2019').replace('"', '\u201d').replace(';', ',').replace('=', '-').replace('\r', ' ').replace('\n', ' '); }

    /** One paper into Capture (it waits there for his OK, nothing is booked). */
    static String send(Context c, File f, String mime) throws Exception {
        String b = "----mo" + System.currentTimeMillis(); String name = safe(f.getName());
        byte[] head = ("--" + b + "\r\nContent-Disposition: form-data; name=\"list\"\r\n\r\n1\r\n--" + b + "\r\nContent-Disposition: form-data; name=\"files[0]\"; filename=\"" + name + "\"\r\nContent-Type: " + mime + "\r\n\r\n").getBytes("UTF-8"), tail = ("\r\n--" + b + "--\r\n").getBytes("UTF-8");
        HttpURLConnection h = to(c, "/api/device/capture"); h.setRequestMethod("POST"); h.setDoOutput(true); h.setRequestProperty("Content-Type", "multipart/form-data; boundary=" + b);
        h.setFixedLengthStreamingMode((int) (head.length + f.length() + tail.length));
        OutputStream o = h.getOutputStream(); o.write(head); InputStream in = new BufferedInputStream(new FileInputStream(f)); byte[] buf = new byte[65536]; int n; while ((n = in.read(buf)) > 0) o.write(buf, 0, n); in.close(); o.write(tail); o.close();
        return read(h);
    }
}
