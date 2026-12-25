package com.moreorderz.capture;

import android.content.Context;
import android.os.Handler;
import android.os.Looper;
import java.io.File;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.io.InputStream;
import java.util.ArrayList;
import java.util.HashSet;
import java.util.List;
import java.util.Set;
import org.json.JSONArray;
import org.json.JSONObject;

/**
 * Owner 26-12 03:33 / 03:50: the basket. Whatever he takes – words, a number, a screenshot, a picture, any file, one or many, from any app of the phone – lies here
 * as its own copy until he sends it or takes it out; taking one never loses another; a restart changes nothing. Nothing leaves the phone from here (that is Out).
 */
final class Tray {
    static final class T { String id = "", name = "", path = "", mime = "", text = "", from = "", kind = "", order = "", note = "", src = "", sha = ""; long at; boolean off; }      // off: stays here when the others go
    private static final Object LOCK = new Object(); private static final Handler H = new Handler(Looper.getMainLooper()); static final List<Runnable> watch = new java.util.concurrent.CopyOnWriteArrayList<Runnable>();
    private static final java.util.concurrent.ExecutorService POOL = java.util.concurrent.Executors.newSingleThreadExecutor(); static final int MOST = 200; static final long ROOM = 400L * 1024 * 1024;

    private static File book(Context c) { return new File(c.getFilesDir(), "tray.json"); } private static File dir(Context c) { File d = new File(c.getFilesDir(), "tray"); d.mkdirs(); return d; }
    static List<T> all(Context c) { synchronized (LOCK) { List<T> l = new ArrayList<T>(); File f = book(c); if (!f.exists()) return l;
        try { byte[] b = new byte[(int) f.length()]; FileInputStream in = new FileInputStream(f); int o = 0, n; while (o < b.length && (n = in.read(b, o, b.length - o)) > 0) o += n; in.close(); JSONArray a = new JSONArray(new String(b, "UTF-8"));
            for (int k = 0; k < a.length(); k++) { JSONObject j = a.getJSONObject(k); T t = new T(); t.id = j.optString("id"); t.name = j.optString("name"); t.path = j.optString("path"); t.mime = j.optString("mime"); t.text = j.optString("text"); t.from = j.optString("from"); t.kind = j.optString("kind"); t.order = j.optString("order"); t.note = j.optString("note"); t.src = j.optString("src"); t.sha = j.optString("sha"); t.at = j.optLong("at"); t.off = j.optBoolean("off"); l.add(t); }
        } catch (Exception e) { l.clear(); f.renameTo(new File(c.getFilesDir(), "tray.bad." + System.currentTimeMillis())); Log.e(c, "tray_book", false, "set aside: " + e.getClass().getSimpleName()); } return l; } }
    private static boolean keep(Context c, List<T> l) { synchronized (LOCK) { try { JSONArray a = new JSONArray(); for (T t : l) a.put(new JSONObject().put("id", t.id).put("name", t.name).put("path", t.path).put("mime", t.mime).put("text", t.text).put("from", t.from).put("kind", t.kind).put("order", t.order).put("note", t.note).put("src", t.src).put("sha", t.sha).put("at", t.at).put("off", t.off));
        File t = new File(c.getFilesDir(), "tray.tmp"); FileOutputStream o = new FileOutputStream(t); o.write(a.toString().getBytes("UTF-8")); o.getFD().sync(); o.close(); return t.renameTo(book(c)); } catch (Exception e) { Log.e(c, "tray_book", false, String.valueOf(e)); return false; } } }
    static int size(Context c) { return all(c).size(); }
    private static void changed(final Context c) { H.post(new Runnable() { public void run() { for (Runnable r : watch) r.run(); Agent.papers(c); } }); }
    private static String id() { return "t" + Long.toString(System.currentTimeMillis(), 36) + Integer.toString((int) (Math.random() * 46655), 36); }

    static final String AGAIN = "It is in the basket already.";
    /** Returns "" when it lies in the basket, else what to tell him. The copy is made first, then it is written into the book. */
    static String add(Context c, InputStream in, String name, String mime, String from, String src) {
        File f = null; try { if (size(c) >= MOST) return "The basket is full (" + MOST + ") – send first."; if (in == null) throw new java.io.IOException("nothing to read"); f = Out.copy(c, in, name); if (f.length() == 0) { Out.drop(f); return "“" + name + "” is empty."; }
            String sha = MyTool.sha(f); long sum = f.length(); synchronized (LOCK) { List<T> l = all(c); for (T t : l) { if (sha.equals(t.sha)) { Out.drop(f); return AGAIN; } if (!t.path.isEmpty()) sum += new File(t.path).length(); } if (sum > ROOM) { Out.drop(f); return "The basket is full (400 MB) – send first."; }
                T t = new T(); t.id = id(); File d = new File(dir(c), t.id), g = new File(d, f.getName()); if (!f.getParentFile().renameTo(d)) throw new java.io.IOException("move"); t.path = g.getPath(); t.name = name; t.mime = mime; t.from = from == null ? "" : from; t.src = src.isEmpty() ? Papers.same(c, name, g.length()) : src; t.sha = sha; t.at = System.currentTimeMillis(); l.add(t); if (!keep(c, l)) { Out.drop(g); throw new java.io.IOException("book"); } src = t.src; }
            if (!src.isEmpty()) Papers.mark(c, src, 'S');
            changed(c); Log.e(c, "take", true, "file " + from); return "";
        } catch (Exception e) { if (f != null) Out.drop(f); Log.e(c, "take", false, "file " + from + " " + e.getClass().getSimpleName() + " " + e.getMessage()); return "“" + name + "” could not be read – please choose it once more."; }
    }
    static String add(Context c, String words, String from) { String w = words == null ? "" : words.trim(); if (w.isEmpty()) return "There were no words."; if (w.length() > 100000) w = w.substring(0, 100000);
        synchronized (LOCK) { List<T> l = all(c); if (l.size() >= MOST) return "The basket is full (" + MOST + ") – send first."; for (T t : l) if (w.equals(t.text)) return AGAIN; T t = new T(); t.id = id(); t.name = "Words"; t.mime = "text/plain"; t.text = w; t.from = from == null ? "" : from; t.at = System.currentTimeMillis(); l.add(t); if (!keep(c, l)) return "It could not be kept – is the phone full?"; } changed(c); Log.e(c, "take", true, "words " + from); return ""; }

    /** A file by its address, off the main thread; a short word on the screen says what happened. */
    static void take(final Context x, final android.net.Uri u, final String name, final String mime, final String from, final String src, final Runnable then) { final Context c = x.getApplicationContext(); POOL.execute(new Runnable() { public void run() { String r; try { String[] n = named(c, u, name, mime); r = add(c, c.getContentResolver().openInputStream(u), n[0], n[1], from, src); } catch (Exception e) { r = "It could not be read – please choose it once more."; Log.e(c, "take", false, "open " + from + " " + e.getClass().getSimpleName()); } final String s = r; H.post(new Runnable() { public void run() { say(c, s); if (then != null) then.run(); } }); } }); }
    /** Many at once, one word at the end. */
    static void many(final Context x, final List<android.net.Uri> us, final String from, final Runnable then) { final Context c = x.getApplicationContext(); POOL.execute(new Runnable() { public void run() { int ok = 0, again = 0; String bad = ""; for (android.net.Uri u : us) { String r; try { String[] n = named(c, u, null, null); r = add(c, c.getContentResolver().openInputStream(u), n[0], n[1], from, ""); } catch (Exception e) { r = "One could not be read – please choose it once more."; Log.e(c, "take", false, "open " + from + " " + e.getClass().getSimpleName()); } if (r.isEmpty()) ok++; else if (r.equals(AGAIN)) again++; else bad = r; }
        final String s = !bad.isEmpty() ? (ok > 0 ? ok + " taken. " : "") + bad : ok == 0 && again > 0 ? AGAIN : ""; H.post(new Runnable() { public void run() { say(c, s); if (then != null) then.run(); } }); } }); }
    static void words(Context c, String w, String from) { say(c, add(c, w, from)); }
    /** One short word, no window – he goes on with what he was doing. */
    static void say(Context c, String r) { int n = size(c); android.widget.Toast.makeText(c, r.isEmpty() ? "✓ In the basket (" + n + ")" : r, r.isEmpty() ? android.widget.Toast.LENGTH_SHORT : android.widget.Toast.LENGTH_LONG).show(); }

    private static String[] named(Context c, android.net.Uri u, String n, String m) {
        if (n == null || n.isEmpty()) { if ("file".equals(u.getScheme())) n = u.getLastPathSegment(); else try { android.database.Cursor k = c.getContentResolver().query(u, new String[] { "_display_name" }, null, null, null); if (k != null) { if (k.moveToFirst()) n = k.getString(0); k.close(); } } catch (Exception e) { } } if (n == null || n.isEmpty()) n = "from the phone";
        if (m == null || m.indexOf('*') >= 0) m = "file".equals(u.getScheme()) ? null : c.getContentResolver().getType(u); if (m == null) m = Seen.mimeOf(n.indexOf('.') < 0 ? n + "." : n); if (n.lastIndexOf('.') < 1) { String e = android.webkit.MimeTypeMap.getSingleton().getExtensionFromMimeType(m); if (e != null) n += "." + e; } return new String[] { n, m }; }

    static T one(Context c, String id) { for (T t : all(c)) if (t.id.equals(id)) return t; return null; }
    static void put(Context c, T x) { synchronized (LOCK) { List<T> l = all(c); for (int k = 0; k < l.size(); k++) if (l.get(k).id.equals(x.id)) { l.set(k, x); keep(c, l); break; } } changed(c); }
    /** Out of the basket. The original on the phone was never touched; a paper of the phone's list stands there again. */
    static T remove(Context c, String id, boolean drop) { T x = null; synchronized (LOCK) { List<T> l = all(c); for (int k = 0; k < l.size(); k++) if (l.get(k).id.equals(id)) { x = l.remove(k); break; } if (x == null || !keep(c, l)) return null; } if (drop) { if (!x.path.isEmpty()) Out.drop(new File(x.path)); if (!x.src.isEmpty()) Papers.mark(c, x.src, 'W'); } changed(c); return x; }
    /** To the tools: first it stands in Out's book, then it leaves the basket. A crash between the two loses nothing; tidy() then takes it out here. */
    static Out.I send(Context c, String id, int dest, String kind) { synchronized (LOCK) { T t = one(c, id); if (t == null) return null; Out.I i = Out.add(c, t.path.isEmpty() ? null : new File(t.path), t.name, t.mime, t.text, dest, t.kind.isEmpty() ? kind : t.kind, t.order, t.note, t.src); remove(c, id, false); return i; } }
    /** Undone or taken back: it lies in the basket again, with everything he had set. */
    static void again(Context c, Out.I i, boolean copy) { try { T t = new T(); t.id = id(); t.name = i.name; t.mime = i.mime; t.text = i.text; t.kind = i.kind; t.order = i.order; t.note = i.note; t.src = i.src; t.at = System.currentTimeMillis(); if (!i.path.isEmpty()) { File f = new File(i.path); if (!f.exists()) return; if (copy) { File g = Out.copy(c, new FileInputStream(f), f.getName()); f = g; } t.sha = MyTool.sha(f); File d = new File(dir(c), t.id), g = new File(d, f.getName()); if (!f.getParentFile().renameTo(d)) return; t.path = g.getPath(); }
        synchronized (LOCK) { List<T> l = all(c); for (T o : l) if (!t.sha.isEmpty() ? t.sha.equals(o.sha) : t.text.equals(o.text)) { if (!t.path.isEmpty()) Out.drop(new File(t.path)); return; } l.add(t); keep(c, l); } changed(c); } catch (Exception e) { Log.e(c, "tray_again", false, String.valueOf(e)); } }
    /** Copies that belong to nothing any more (a crash in the middle) go after a day. */
    static void tidy(Context c) { synchronized (LOCK) { Set<String> gone = new HashSet<String>(); for (Out.I i : Out.all(c)) if (!i.path.isEmpty()) gone.add(i.path); List<T> l = all(c); boolean ch = false; for (int k = l.size() - 1; k >= 0; k--) if (!l.get(k).path.isEmpty() && gone.contains(l.get(k).path)) { l.remove(k); ch = true; } if (ch) keep(c, l); Set<String> used = new HashSet<String>(); for (T t : l) if (!t.path.isEmpty()) used.add(new File(t.path).getParent()); for (Out.I i : Out.all(c)) if (!i.path.isEmpty()) used.add(new File(i.path).getParent()); File[] fs = dir(c).listFiles(); if (fs != null) for (File d : fs) if (d.isDirectory() && !used.contains(d.getPath()) && System.currentTimeMillis() - d.lastModified() > 86400000L) { File[] in = d.listFiles(); if (in != null) for (File x : in) x.delete(); d.delete(); } } }

    /** {what it is, facts}: words by their number, files by what the phone read in them. */
    static String[] says(Context c, T t) { if (t.path.isEmpty()) { String[] w = Words.what(t.text); return new String[] { w[0], w[1] }; } String[] g = Brief.got(c, t.id); return g != null && !g[0].isEmpty() ? new String[] { g[0], g[1] } : t.mime.startsWith("image/") ? new String[] { t.name.toLowerCase().startsWith("screen") ? "Screenshot" : "Picture", "" } : new String[] { "", "" }; }
    static String kind(Context c, T t) { return !t.kind.isEmpty() ? t.kind : MyTool.KINDS[t.path.isEmpty() ? Words.kind(Words.what(t.text)[0]) : Out.kind(t.name, Brief.kind(c, t.id))]; }
}
