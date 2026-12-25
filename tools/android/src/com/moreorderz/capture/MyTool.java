package com.moreorderz.capture;

import android.content.Context;
import android.content.SharedPreferences;
import android.net.Uri;
import android.util.Base64;
import java.io.ByteArrayOutputStream;
import java.io.File;
import java.io.FileInputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.io.RandomAccessFile;
import java.net.HttpURLConnection;
import java.net.URL;
import java.security.MessageDigest;
import java.util.ArrayList;
import java.util.HashSet;
import java.util.List;
import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;

/**
 * Owner 25-12 16:35: one agent for both of his tools. This is MY TOOL's own door for a phone (the same his MY TOOL Basket uses): hand in a file, ask for the
 * short names of the open orders, take back what was sent. The link comes once from MY TOOL (Connect this phone › Copy the code), stays on this phone only and
 * is switched off in MY TOOL (Suppliers › Upload links › My phone).
 */
final class MyTool {
    /** Its own words for what a paper is – they must stay exactly these. */
    static final String[] KINDS = { "Other — decide in MY TOOL", "Payment receipt", "Invoice / PI", "Packing list", "Inspection report", "Freight / tracking number", "Product info / photo", "Price or quote from the supplier", "Supplier chat", "Note" };
    private static final int PIECE = 512 * 1024; static final long MAX = 25L * 1024 * 1024;
    private static SharedPreferences sp(Context c) { return c.getSharedPreferences("mo", 0); }
    private static String tok(Context c) { return sp(c).getString("mt_tok", ""); }
    static boolean open(Context c) { return !tok(c).isEmpty(); }
    static void close(Context c) { sp(c).edit().remove("mt_tok").remove("mt_orders").apply(); }

    /** The code he copied in MY TOOL: mytoolbasket://link?u=…&g=…&d=… Null when it is one, else what is wrong. */
    static String connect(Context c, String code) {
        try { Uri u = Uri.parse(code == null ? "" : code.trim()); if (!"mytoolbasket".equals(u.getScheme()) || !"link".equals(u.getHost())) return "The code from MY TOOL is not copied yet.";
            String t = u.getQueryParameter("u"); if (t == null || !t.matches("[A-Za-z0-9_-]{24,80}")) return "The code was not complete – copy it again in MY TOOL.";
            JSONObject r = call(c, new JSONObject().put("op", "supplierInfo").put("tok", t)); if (!r.optBoolean("ok")) return "MY TOOL does not know this code. Press Connect there again.";
            sp(c).edit().putString("mt_tok", t).apply(); orders(c, r); if (orders(c).isEmpty()) { String d = u.getQueryParameter("d"); if (d != null) try { sp(c).edit().putString("mt_orders", new JSONArray(d).toString()).apply(); } catch (JSONException e) { } } return null;
        } catch (IOException e) { return "No internet just now – try again."; } catch (Exception e) { return "MY TOOL did not answer as expected – try again."; }
    }
    private static void orders(Context c, JSONObject info) { JSONObject b = info.optJSONObject("brief"); JSONArray a = b == null ? null : b.optJSONArray("orders"), n = new JSONArray(); for (int i = 0; a != null && i < a.length() && i < 200; i++) { JSONObject o = a.optJSONObject(i); if (o != null && !o.optString("t").isEmpty()) n.put(o.optString("t")); }
        if (n.length() > 0) sp(c).edit().putString("mt_orders", n.toString()).putLong("mt_at", System.currentTimeMillis()).apply(); }
    /** "076 · ear wax · …" – the open orders as MY TOOL names them. */
    static List<String> orders(Context c) { List<String> l = new ArrayList<String>(); try { JSONArray a = new JSONArray(sp(c).getString("mt_orders", "[]")); for (int i = 0; i < a.length(); i++) if (!a.optString(i).isEmpty()) l.add(a.optString(i)); } catch (JSONException e) { } return l; }
    /** Now and then, off the main thread: the list grows with his orders. */
    static void fresh(Context c) { if (!open(c) || System.currentTimeMillis() - sp(c).getLong("mt_at", 0) < 20 * 60000L) return; try { orders(c, call(c, new JSONObject().put("op", "supplierInfo").put("tok", tok(c)))); } catch (Exception e) { } }

    static String sha(File f) throws IOException { try { MessageDigest d = MessageDigest.getInstance("SHA-256"); InputStream in = new FileInputStream(f); byte[] b = new byte[65536]; int n; while ((n = in.read(b)) > 0) d.update(b, 0, n); in.close(); return hex(d.digest()); } catch (java.security.NoSuchAlgorithmException e) { throw new IOException("sha"); } }
    private static String sha(byte[] b, int n) throws IOException { try { MessageDigest d = MessageDigest.getInstance("SHA-256"); d.update(b, 0, n); return hex(d.digest()); } catch (java.security.NoSuchAlgorithmException e) { throw new IOException("sha"); } }
    private static String hex(byte[] b) { StringBuilder s = new StringBuilder(); for (byte x : b) s.append(String.format("%02x", x)); return s.toString(); }

    /** "For 076 · Invoice / PI — note": MY TOOL reads the order's number out of it; without an order it stays in its Inbox. */
    static String num(String order) { java.util.regex.Matcher m = java.util.regex.Pattern.compile("^\\s*#?(\\d{1,4})\\b").matcher(order == null ? "" : order); return m.find() ? m.group(1) : ""; }
    static String head(String order, String kind, String note) { String n = num(order), h = n.isEmpty() ? "" : "For " + n; if (!kind.isEmpty()) h += (h.isEmpty() ? "" : " · ") + kind; if (!note.isEmpty()) h += (h.isEmpty() ? "" : " — ") + note; return h.length() > 290 ? h.substring(0, 290) : h; }
    private static JSONObject what(Context c, String op, String once, String sha, String kind, String head) throws JSONException { return new JSONObject().put("op", op).put("tok", tok(c)).put("sha", sha).put("kind", kind).put("note", head).put("once", once); }

    /** One file in. Small in one packet, bigger in pieces (after a break only what is missing goes). The answer must carry our own fingerprint. */
    static JSONObject send(Context c, File f, String name, String mime, String kind, String head, String once) throws Exception {
        if (f.length() > MAX) return new JSONObject().put("error", "it is bigger than 25 MB"); String h = sha(f); JSONObject b = what(c, "supplierUpload", once, h, kind, head).put("name", name).put("mime", mime), r;
        if (f.length() <= PIECE) { byte[] x = new byte[(int) f.length()]; InputStream in = new FileInputStream(f); int o = 0, n; while (o < x.length && (n = in.read(x, o, x.length - o)) > 0) o += n; in.close(); r = call(c, b.put("b64", Base64.encodeToString(x, Base64.NO_WRAP))); }
        else r = pieces(c, f, b, h);
        if (r.optBoolean("ok") && !h.equals(r.optString("sha", ""))) return new JSONObject().put("error", "MY TOOL received something else"); return r;
    }
    private static JSONObject pieces(Context c, File f, JSONObject b, String h) throws Exception {
        long len = f.length(); int n = (int) ((len + PIECE - 1) / PIECE); JSONObject base = new JSONObject().put("op", "supplierPart").put("tok", tok(c)).put("sha", h).put("size", len).put("n", n), r = null;
        for (int round = 0; round < 3; round++) {
            r = call(c, new JSONObject(base.toString()).put("ask", true)); if (!r.optBoolean("ok")) return r; HashSet<Integer> there = new HashSet<Integer>(); JSONArray a = r.optJSONArray("have"); for (int i = 0; a != null && i < a.length(); i++) there.add(a.optInt(i));
            RandomAccessFile in = new RandomAccessFile(f, "r"); try { byte[] buf = new byte[PIECE]; for (int i = 0; i < n; i++) { if (there.contains(i)) continue; in.seek((long) i * PIECE); int want = (int) Math.min(PIECE, len - (long) i * PIECE); in.readFully(buf, 0, want);
                r = call(c, new JSONObject(base.toString()).put("i", i).put("ph", sha(buf, want)).put("b64", Base64.encodeToString(buf, 0, want, Base64.NO_WRAP))); if (!r.optBoolean("ok") && !r.optBoolean("again")) return r; } } finally { in.close(); }
            JSONObject e = new JSONObject(b.toString()).put("op", "supplierPart").put("size", len).put("n", n).put("end", true); r = call(c, e); if (r.optBoolean("ok") || !r.optBoolean("again")) return r;
        }
        return r;
    }
    /** Sent by mistake: only what this phone sent, only while nobody has worked on it there. */
    static JSONObject back(Context c, String sha, String kind, String head, String once) throws Exception { return call(c, what(c, "supplierBack", once, sha, kind, head)); }

    private static JSONObject call(Context c, JSONObject b) throws IOException {
        HttpURLConnection h = (HttpURLConnection) new URL(c.getString(R.string.mytool_url) + "/gw").openConnection(); h.setInstanceFollowRedirects(false); h.setConnectTimeout(15000); h.setReadTimeout(90000); h.setRequestMethod("POST"); h.setDoOutput(true); h.setRequestProperty("Content-Type", "text/plain;charset=utf-8");
        byte[] x = b.toString().getBytes("UTF-8"); h.setFixedLengthStreamingMode(x.length); OutputStream o = h.getOutputStream(); o.write(x); o.close(); int code = h.getResponseCode();
        InputStream in = code >= 400 ? h.getErrorStream() : h.getInputStream(); ByteArrayOutputStream bo = new ByteArrayOutputStream(); byte[] buf = new byte[8192]; int n; if (in != null) while ((n = in.read(buf)) > 0) bo.write(buf, 0, n); h.disconnect();
        try { return new JSONObject(new String(bo.toByteArray(), "UTF-8")); } catch (JSONException e) { throw new IOException("MY TOOL answered with a page (" + code + ")"); }
    }
}
