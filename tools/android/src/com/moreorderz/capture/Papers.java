package com.moreorderz.capture;

import android.content.Context;
import android.os.Environment;
import java.io.BufferedReader;
import java.io.File;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.io.InputStreamReader;
import java.util.ArrayList;
import java.util.Collections;
import java.util.Comparator;
import java.util.HashMap;
import java.util.List;
import java.util.Map;

/**
 * Owner 24-12 18:17, 26-12 03:37: new papers (PDF, Excel, Word, CSV) anywhere on the phone are noticed quietly and stand in ONE list on the phone.
 * Nothing leaves the phone until he presses Send there. Only files are looked at – no chat, no picture, no contact.
 * States: W waits for his yes · Q he pressed Send, there was no internet: it goes by itself · S sent · N not business. The list is a small file inside the app.
 */
final class Papers {
    static final class P { char st; String path; long size, at; P(char s, String p, long z, long a) { st = s; path = p; size = z; at = a; } String id() { return path + "|" + size + "|" + at; } String name() { return new File(path).getName(); } }
    private static final Object LOCK = new Object();
    static final String KINDS = "pdf xls xlsx csv doc docx";

    static boolean on(Context c) { return c.getSharedPreferences("mo", 0).getBoolean("papers", true); }

    static boolean wanted(String name) { int d = name.lastIndexOf('.'); return d > 0 && !name.startsWith(".") && (" " + KINDS + " ").contains(" " + name.substring(d + 1).toLowerCase() + " "); }
    static String mime(String name) {
        String e = name.substring(name.lastIndexOf('.') + 1).toLowerCase();
        return e.equals("pdf") ? "application/pdf" : e.equals("csv") ? "text/csv" : e.equals("xls") ? "application/vnd.ms-excel" : e.equals("xlsx") ? "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" : e.equals("doc") ? "application/msword" : "application/vnd.openxmlformats-officedocument.wordprocessingml.document";
    }

    /** Owner 26-12 03:37: the whole phone, not WhatsApp alone. {key, name, how many folders deep, paths…}; each has its own on / off. (Android shows no app the inside of Gmail or WeChat; what they save lands in Downloads.) */
    static final String[][] PLACES = { { "wab", "WhatsApp Business", "0", "Android/media/com.whatsapp.w4b/WhatsApp Business/Media/WhatsApp Business Documents", "WhatsApp Business/Media/WhatsApp Business Documents" }, { "wa", "WhatsApp", "0", "Android/media/com.whatsapp/WhatsApp/Media/WhatsApp Documents", "WhatsApp/Media/WhatsApp Documents" }, { "dl", "Downloads", "2", "Download" }, { "doc", "Documents", "1", "Documents" } };
    static boolean on(Context c, String key) { return c.getSharedPreferences("mo", 0).getBoolean("place_" + key, true); }
    static void on(Context c, String key, boolean on) { SEEN.clear(); c.getSharedPreferences("mo", 0).edit().putBoolean("place_" + key, on).apply(); }
    static String place(String path) { for (String[] p : PLACES) for (int i = 3; i < p.length; i++) if (path.contains("/" + p[i] + "/")) return p[1]; return "Phone"; }
    private static List<File> tree; private static long treeAt;
    static synchronized List<File> folders(Context c) { if (tree != null && !SEEN.isEmpty() && System.currentTimeMillis() - treeAt < 600000) return tree; treeAt = System.currentTimeMillis(); File r = Environment.getExternalStorageDirectory(); List<File> l = new ArrayList<File>(); for (String[] p : PLACES) if (on(c, p[0])) for (int i = 3; i < p.length; i++) deep(new File(r, p[i]), Integer.parseInt(p[2]), l); return tree = l; }
    private static void deep(File d, int n, List<File> l) { if (l.size() > 150) return; l.add(d); if (n <= 0) return; File[] fs = d.listFiles(); if (fs != null) for (File f : fs) if (f.isDirectory() && !f.getName().startsWith(".")) deep(f, n - 1, l); }
    /* a folder whose own time has not changed has nothing new: it is not read again (battery) */
    private static final Map<String, Long> SEEN = new java.util.concurrent.ConcurrentHashMap<String, Long>();
    /** Can the folder be read at all? (else step 5 of the app is missing, or WhatsApp Business is not on this phone) */
    static boolean readable(Context c) { for (File f : folders(c)) if (f.isDirectory() && f.list() != null) return true; return false; }

    private static File book(Context c) { return new File(c.getFilesDir(), "papers.txt"); }
    static List<P> all(Context c) {
        synchronized (LOCK) { List<P> l = new ArrayList<P>(); File f = book(c); if (!f.exists()) return l;
            try { BufferedReader r = new BufferedReader(new InputStreamReader(new FileInputStream(f), "UTF-8")); String s;
                while ((s = r.readLine()) != null) { String[] x = s.split("\t"); if (x.length == 4 && x[0].length() == 1) try { l.add(new P(x[0].charAt(0), x[1], Long.parseLong(x[2]), Long.parseLong(x[3]))); } catch (NumberFormatException e) { } } r.close();
            } catch (Exception e) { } return l; }
    }
    private static void keep(Context c, List<P> l) {
        synchronized (LOCK) { StringBuilder b = new StringBuilder(); int from = Math.max(0, l.size() - 1500); for (int i = from; i < l.size(); i++) { P p = l.get(i); b.append(p.st).append('\t').append(p.path.replace('\t', ' ').replace('\n', ' ')).append('\t').append(p.size).append('\t').append(p.at).append('\n'); }
            try { File t = new File(c.getFilesDir(), "papers.tmp"); FileOutputStream o = new FileOutputStream(t); o.write(b.toString().getBytes("UTF-8")); o.close(); t.renameTo(book(c)); } catch (Exception e) { } }
    }

    /** Looks for new files. Returns how many wait for his yes. The first time only the last 3 days – never years of old papers at once. */
    static int scan(Context c) {
        synchronized (LOCK) {
            if (!on(c)) return 0;
            android.content.SharedPreferences sp = c.getSharedPreferences("mo", 0); long since = sp.getLong("papers_from", 0), now = System.currentTimeMillis(); if (since == 0) { since = now - 3L * 86400000L; sp.edit().putLong("papers_from", since).apply(); } long rest = sp.getLong("places_from", 0); if (rest == 0) { rest = now - 3L * 86400000L; sp.edit().putLong("places_from", rest).apply(); }
            List<P> l = all(c); Map<String, P> by = new HashMap<String, P>(); for (P p : l) by.put(p.id(), p); boolean chg = false;
            for (File d : folders(c)) { long dm = d.lastModified(); Long was = SEEN.get(d.getPath()); if (was != null && was == dm && now - dm > 60000) continue; File[] fs = d.listFiles(); if (fs == null) continue; SEEN.put(d.getPath(), dm); if (was != null && was != dm) treeAt = 0;      // something came or went here, perhaps a folder: the folders are looked up anew next time
                long from = d.getPath().contains("com.whatsapp.w4b") || d.getPath().contains("WhatsApp Business") ? since : rest;
                for (File f : fs) { long at = f.lastModified(), z = f.length(); if (at < from || now - at < 8000 || z == 0 || z > 15L * 1024 * 1024 || !f.isFile() || !wanted(f.getName())) continue;
                    P p = new P('W', f.getPath(), z, at); if (!by.containsKey(p.id())) { by.put(p.id(), p); l.add(p); chg = true; Log.e(c, "paper_new", true, f.getName().substring(f.getName().lastIndexOf('.') + 1)); } } }
            int w = 0; for (int i = l.size() - 1; i >= 0; i--) { P p = l.get(i); if (p.st != 'W') continue; if (new File(p.path).exists()) { if (shown(c, p)) w++; } else { l.remove(i); chg = true; } }      // taken away on the phone: not waiting any more
            if (chg) keep(c, l); return w;
        }
    }

    private static boolean shown(Context c, P p) { String n = place(p.path); for (String[] x : PLACES) if (x[1].equals(n)) return on(c, x[0]); return true; }
    static List<P> waiting(Context c) { List<P> o = new ArrayList<P>(); for (P p : all(c)) if (p.st == 'W' && new File(p.path).exists() && shown(c, p)) o.add(p); Collections.sort(o, new Comparator<P>() { public int compare(P a, P b) { return a.at < b.at ? 1 : a.at > b.at ? -1 : 0; } }); return o; }
    // ---------- owner 25-12 16:35: pressed once is enough – without internet it is kept here (its own copy, WhatsApp may tidy up) and goes by itself ----------
    static List<P> queued(Context c) { List<P> o = new ArrayList<P>(); for (P p : all(c)) if (p.st == 'Q') o.add(p); return o; }
    private static File copyOf(Context c, P p) { return new File(new File(new File(c.getFilesDir(), "out"), Integer.toHexString(p.id().hashCode())), p.name()); }
    static File file(Context c, P p) { File k = copyOf(c, p); return k.exists() ? k : new File(p.path); }
    static void queue(Context c, P p) {
        File k = copyOf(c, p); try { if (!k.exists()) { k.getParentFile().mkdirs(); File t = new File(k.getParentFile(), "part"); FileInputStream in = new FileInputStream(p.path); FileOutputStream o = new FileOutputStream(t); byte[] b = new byte[65536]; int n; while ((n = in.read(b)) > 0) o.write(b, 0, n); in.close(); o.close(); t.renameTo(k); } } catch (Exception e) { }
        mark(c, p.id(), 'Q');
    }
    static void sent(Context c, P p) { mark(c, p.id(), 'S'); File k = copyOf(c, p); if (k.exists()) { k.delete(); k.getParentFile().delete(); } }
    static volatile boolean sending;
    /** What he already said yes to and could not go. Called while the phone is in use; stops at the first sign of no internet. Returns how many went. */
    static int flush(Context c) {
        if (sending || !Door.open(c)) return 0; List<P> q = queued(c); if (q.isEmpty()) return 0; sending = true; int n = 0;
        try { for (P p : q) { File f = file(c, p); if (!f.exists()) { mark(c, p.id(), 'N'); Log.e(c, "paper_later", false, "gone from the phone"); continue; }
            try { Door.send(c, f, mime(p.name())); sent(c, p); n++; }
            catch (SecurityException e) { Door.set(c, "", ""); break; }
            catch (java.io.IOException e) { break; }
            catch (Exception e) { mark(c, p.id(), 'W'); Log.e(c, "paper_later", false, String.valueOf(e.getMessage())); } }
        } finally { sending = false; } if (n > 0) Log.e(c, "paper_later", true, n + " went"); return n;
    }
    /** The paper of the list that is this very file (taken from Share or by its name): it leaves the list, so nothing stands there twice. */
    static String same(Context c, String name, long size) { for (P p : all(c)) if (p.st == 'W' && p.size == size && p.name().equals(name)) return p.id(); return ""; }
    static void mark(Context c, String id, char st) { synchronized (LOCK) { List<P> l = all(c); for (P p : l) if (p.id().equals(id)) p.st = st; keep(c, l); } }
}
