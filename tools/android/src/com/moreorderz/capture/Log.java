package com.moreorderz.capture;

import android.content.Context;
import android.content.SharedPreferences;
import android.os.Build;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.util.ArrayList;
import java.util.List;
import java.util.UUID;

/**
 * Owner 05-12 03:22: "there must be a way to know what you built works". Every step of the agent is reported to the tool (/agent-log):
 * which step, ok or not, why – never message text, never a picture, never a password. Sent in small batches; the developer reads them on the server.
 */
public final class Log {
    private static final List<String> q = new ArrayList<String>(); private static long sent, hourStart; private static int inHour;

    private static String esc(String s) { if (s == null) return ""; s = s.length() > 900 ? s.substring(0, 900) : s; return s.replace("\\", "\\\\").replace("\"", "\\\"").replace("\n", " ").replace("\r", " "); }
    static String install(Context c) { SharedPreferences p = c.getSharedPreferences("mo", 0); String id = p.getString("install", null); if (id == null) { id = UUID.randomUUID().toString().substring(0, 12); p.edit().putString("install", id).apply(); } return id; }

    public static void e(final Context c, String event, boolean ok, String detail) {
        android.util.Log.i("MOAgent", event + " " + ok);
        long now = System.currentTimeMillis(); if (now - hourStart > 3600000) { hourStart = now; inHour = 0; } if (++inHour > 400) return;
        synchronized (q) { q.add("{\"event\":\"" + esc(event) + "\",\"ok\":" + ok + ",\"detail\":\"" + esc(detail) + "\"}"); }
        if (!ok || q.size() >= 15 || now - sent > 20000) flush(c);
    }

    public static void flush(final Context c) {
        final String body; synchronized (q) { if (q.isEmpty()) return; StringBuilder b = new StringBuilder(); for (int i = 0; i < q.size(); i++) { if (i > 0) b.append(','); b.append(q.get(i)); } q.clear(); body = b.toString(); }
        sent = System.currentTimeMillis(); final Context app = c.getApplicationContext();
        new Thread(new Runnable() { public void run() {
            try { String ver = app.getPackageManager().getPackageInfo(app.getPackageName(), 0).versionName;
                String json = "{\"install\":\"" + install(app) + "\",\"ver\":\"" + esc(ver) + "\",\"model\":\"" + esc(Build.MANUFACTURER + " " + Build.MODEL) + "\",\"android\":\"" + Build.VERSION.RELEASE + "\",\"events\":[" + body + "]}";
                HttpURLConnection h = (HttpURLConnection) new URL(app.getString(R.string.base_url) + "/agent-log").openConnection(); h.setConnectTimeout(8000); h.setReadTimeout(8000);
                h.setDoOutput(true); h.setRequestMethod("POST"); h.setRequestProperty("Content-Type", "application/json"); h.setRequestProperty("Accept", "application/json");
                OutputStream o = h.getOutputStream(); o.write(json.getBytes("UTF-8")); o.close(); h.getResponseCode(); h.disconnect();
            } catch (Exception e) { }
        } }).start();
    }
}
