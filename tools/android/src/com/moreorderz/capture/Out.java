package com.moreorderz.capture;

import android.content.Context;
import android.net.Uri;
import android.os.Handler;
import android.os.Looper;
import java.io.File;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.util.ArrayList;
import java.util.List;
import org.json.JSONArray;
import org.json.JSONObject;

/**
 * Everything he said yes to, for MoreOrderz, MY TOOL or both (owner 25-12 16:35). Each thing is kept here as its own copy first; it leaves the phone 10 seconds
 * later (until then Undo = nobody ever saw it), to each tool on its own: one that could not be reached is tried again, the other is never sent twice.
 * State per tool: "-" not chosen · W waits / on its way · S arrived · E the tool said no · B taken back.
 */
final class Out {
    static final int MO = 1, MT = 2, WAIT = 10000;
    static final class I { String id = "", name = "", path = "", mime = "", text = "", kind = "", order = "", note = "", src = "", mo = "-", mt = "-", moErr = "", mtErr = "", placed = "", look = "", sha = ""; long at, due, moId; int tries; boolean again, moTry, mtTry;      // …Try: an attempt began and its answer never came – it may be there already
        boolean open() { return mo.equals("W") || mt.equals("W"); } boolean arrived() { return mo.equals("S") || mt.equals("S"); } }
    private static final Object LOCK = new Object(), RUN = new Object(); private static final Handler H = new Handler(Looper.getMainLooper()); static final List<Runnable> watch = new java.util.concurrent.CopyOnWriteArrayList<Runnable>();

    private static File dir(Context c) { File d = new File(c.getFilesDir(), "out2"); d.mkdirs(); return d; }
    private static File book(Context c) { return new File(c.getFilesDir(), "out.json"); }
    static List<I> all(Context c) { synchronized (LOCK) { List<I> l = new ArrayList<I>(); File f = book(c); if (!f.exists()) return l;
        try { byte[] b = new byte[(int) f.length()]; FileInputStream in = new FileInputStream(f); int o = 0, n; while (o < b.length && (n = in.read(b, o, b.length - o)) > 0) o += n; in.close(); JSONArray a = new JSONArray(new String(b, "UTF-8"));
            for (int k = 0; k < a.length(); k++) { JSONObject j = a.getJSONObject(k); I i = new I(); i.id = j.optString("id"); i.name = j.optString("name"); i.path = j.optString("path"); i.mime = j.optString("mime"); i.text = j.optString("text"); i.kind = j.optString("kind"); i.order = j.optString("order"); i.note = j.optString("note"); i.src = j.optString("src"); i.mo = j.optString("mo", "-"); i.mt = j.optString("mt", "-"); i.moErr = j.optString("moErr"); i.mtErr = j.optString("mtErr"); i.placed = j.optString("placed"); i.look = j.optString("look"); i.sha = j.optString("sha"); i.at = j.optLong("at"); i.due = j.optLong("due"); i.moId = j.optLong("moId"); i.again = j.optBoolean("again"); i.moTry = j.optBoolean("moTry"); i.mtTry = j.optBoolean("mtTry"); i.tries = j.optInt("tries"); l.add(i); }
        } catch (Exception e) { l.clear(); f.renameTo(new File(c.getFilesDir(), "out.bad." + System.currentTimeMillis())); Log.e(c, "out_book", false, "set aside: " + e.getClass().getSimpleName()); } return l; } }      // an unreadable book is kept, never written over
    private static void keep(Context c, List<I> l) { synchronized (LOCK) { try { JSONArray a = new JSONArray(); for (I i : l) a.put(new JSONObject().put("id", i.id).put("name", i.name).put("path", i.path).put("mime", i.mime).put("text", i.text).put("kind", i.kind).put("order", i.order).put("note", i.note).put("src", i.src).put("mo", i.mo).put("mt", i.mt).put("moErr", i.moErr).put("mtErr", i.mtErr).put("placed", i.placed).put("look", i.look).put("sha", i.sha).put("at", i.at).put("due", i.due).put("moId", i.moId).put("again", i.again).put("moTry", i.moTry).put("mtTry", i.mtTry).put("tries", i.tries));
        File t = new File(c.getFilesDir(), "out.tmp"); FileOutputStream o = new FileOutputStream(t); o.write(a.toString().getBytes("UTF-8")); o.getFD().sync(); o.close(); if (!t.renameTo(book(c))) throw new IOException("rename"); } catch (Exception e) { Log.e(c, "out_book", false, String.valueOf(e)); } } }
    static I one(Context c, String id) { for (I i : all(c)) if (i.id.equals(id)) return i; return null; }
    private static void put(Context c, I x) { synchronized (LOCK) { List<I> l = all(c); for (int k = 0; k < l.size(); k++) if (l.get(k).id.equals(x.id)) { l.set(k, x); keep(c, l); break; } } changed(); }
    private static void changed() { H.post(new Runnable() { public void run() { for (Runnable r : watch) r.run(); } }); }

    /** Takes its own copy at once (the file may be gone from WhatsApp later; a shared one may be read only now). */
    static File copy(Context c, InputStream in, String name) throws IOException { String s = name.replaceAll("[\\\\/:*?\"<>|\\p{Cntrl}]", "_"); if (s.length() > 110) s = s.substring(s.length() - 110); File d = new File(dir(c), Long.toString(System.nanoTime(), 36)); d.mkdirs(); File f = new File(d, s); FileOutputStream o = new FileOutputStream(f); byte[] b = new byte[65536]; int n; while ((n = in.read(b)) > 0) { o.write(b, 0, n); if (f.length() > 60L * 1024 * 1024) { o.close(); f.delete(); throw new IOException("too big"); } } in.close(); o.close(); return f; }
    static void drop(File f) { if (f == null) return; f.delete(); if (f.getParentFile() != null) f.getParentFile().delete(); }

    static I add(Context c, File own, String name, String mime, String text, int dest, String kind, String order, String note, String src) {
        I i = new I(); i.id = "mo-" + Long.toString(System.currentTimeMillis(), 36) + Integer.toString((int) (Math.random() * 46655), 36); i.path = own == null ? "" : own.getPath(); i.name = name; i.mime = mime; i.text = text == null ? "" : text; i.kind = kind; i.order = order; i.note = note; i.src = src; i.at = System.currentTimeMillis(); i.due = i.at + WAIT;
        i.mo = (dest & MO) != 0 ? "W" : "-"; i.mt = (dest & MT) != 0 ? "W" : "-"; synchronized (LOCK) { List<I> l = all(c); l.add(i); keep(c, l); } changed(); soon(c, WAIT + 200); Log.e(c, "out_add", true, dest == 3 ? "both" : dest == 2 ? "mytool" : "moreorderz"); return i;
    }
    /** Undo before it left: as if it was never pressed. False when it is already on its way. */
    static boolean undo(Context c, String id) { I u = one(c, id); if (!undo0(c, id)) return false; Tray.again(c, u, false); return true; }      // it lies in the basket again
    private static boolean undo0(Context c, String id) { synchronized (LOCK) { List<I> l = all(c); for (int k = 0; k < l.size(); k++) { I i = l.get(k); if (!i.id.equals(id)) continue; if (i.due == 0 || !i.open()) return false; l.remove(k); keep(c, l); Log.e(c, "out_undo", true, ""); changed(); return true; } } return false; }
    static void now(Context c, String id) { synchronized (LOCK) { I i = one(c, id); if (i == null || i.due == 0) return; i.due = 1; put(c, i); } soon(c, 0); }
    static void again(Context c, String id) { synchronized (LOCK) { I i = one(c, id); if (i == null) return; if (i.mo.equals("E")) i.mo = "W"; if (i.mt.equals("E")) i.mt = "W"; i.moErr = i.mtErr = ""; i.tries = 0; put(c, i); } soon(c, 0); }
    static void forget(Context c, String id) { synchronized (LOCK) { List<I> l = all(c); for (int k = 0; k < l.size(); k++) if (l.get(k).id.equals(id)) { I i = l.remove(k); if (!i.path.isEmpty()) drop(new File(i.path)); break; } keep(c, l); } changed(); }

    static void soon(final Context x, long ms) { final Context c = x.getApplicationContext(); H.postDelayed(new Runnable() { public void run() { new Thread(new Runnable() { public void run() { Out.run(c); } }).start(); } }, ms); }
    /** Sends what is due. Called after the 10 seconds, and by the agent while the phone is in use (so also when the internet is back). */
    static void run(Context c) {
        synchronized (RUN) { boolean moOff = false, mtOff = false;
            for (I w : all(c)) { if (!w.open() || w.due > System.currentTimeMillis()) continue; I i; synchronized (LOCK) { i = one(c, w.id); if (i == null || !i.open()) continue; i.due = 0; put(c, i); }      // from here Undo no longer holds it; "take back" does
                if (i.mo.equals("W") && !moOff) { boolean was = i.moTry; try { if (!Door.open(c)) throw new SecurityException("not connected"); i.moTry = true; put(c, i); String a = i.path.isEmpty() ? Door.text(c, i.text) : Door.send(c, new File(i.path), i.mime, i.name); JSONObject o = new JSONObject(a).getJSONArray("items").getJSONObject(0); i.moId = o.optLong("id"); i.again = o.has("again") && !"SKIPPED".equals(o.optString("was")) && !(was && "NEW".equals(o.optString("was"))); i.mo = "S"; i.moErr = ""; i.moTry = false; Log.e(c, "out_mo", true, ""); }
                    catch (SecurityException e) { i.moTry = was; if ("401".equals(e.getMessage())) Door.set(c, "", ""); i.moErr = "This phone is not connected to MoreOrderz – connect it, then it goes by itself."; moOff = true; }
                    catch (Busy e) { if (++i.tries > 6) { i.mo = "E"; i.moErr = "MoreOrderz did not take it (" + e.getMessage() + ")."; } else i.moErr = "MoreOrderz is busy – it is tried again by itself."; Log.e(c, "out_mo", false, e.getMessage()); moOff = true; }
                    catch (IOException e) { if (noLine(e)) i.moTry = was; i.moErr = "No internet – it goes by itself."; moOff = true; }
                    catch (Exception e) { i.moTry = false; i.mo = "E"; i.moErr = "MoreOrderz did not take it: " + Door.why(e); Log.e(c, "out_mo", false, String.valueOf(e.getMessage())); } save(c, i); }
                if (i.mt.equals("W") && !mtOff) { boolean was = i.mtTry; File f = null; try { if (!MyTool.open(c)) { i.mtErr = "This phone is not connected to MY TOOL – connect it, then it goes by itself."; mtOff = true; } else { f = i.path.isEmpty() ? words(c, i) : new File(i.path); i.sha = MyTool.sha(f); i.mtTry = true; put(c, i); JSONObject r = MyTool.send(c, f, i.path.isEmpty() ? f.getName() : i.name, i.path.isEmpty() ? "text/plain" : i.mime, i.kind, MyTool.head(i.order, i.kind, i.note), i.id);
                        if (r.optBoolean("ok") || !r.optBoolean("again")) i.mtTry = false; if (r.optBoolean("ok")) { i.mt = "S"; i.mtErr = ""; i.placed = r.optString("placed"); i.look = r.optString("look"); Log.e(c, "out_mt", true, i.placed.isEmpty() ? "inbox" : "order"); } else if (r.optBoolean("again") && ++i.tries <= 6) i.mtErr = "It is tried again by itself."; else { i.mt = "E"; i.mtErr = "MY TOOL did not take it: " + r.optString("error", "no reason given"); Log.e(c, "out_mt", false, r.optString("error")); } } }
                    catch (Busy e) { if (++i.tries > 6) { i.mt = "E"; i.mtErr = "MY TOOL did not take it (" + e.getMessage() + ")."; } else i.mtErr = "MY TOOL is busy – it is tried again by itself."; Log.e(c, "out_mt", false, e.getMessage()); mtOff = true; }
                    catch (java.io.FileNotFoundException e) { i.mtTry = was; i.mt = "E"; i.mtErr = "The file is no longer on the phone."; }
                    catch (IOException e) { if (noLine(e)) i.mtTry = was; i.mtErr = "No internet – it goes by itself."; mtOff = true; Log.e(c, "out_mt", false, "io " + e.getClass().getSimpleName()); }
                    catch (Exception e) { i.mt = "E"; i.mtErr = "MY TOOL did not take it."; Log.e(c, "out_mt", false, String.valueOf(e)); } if (f != null && i.path.isEmpty()) f.delete(); save(c, i); }
                if (!i.open() && i.arrived()) { int d = (i.mo.equals("-") ? 0 : MO) | (i.mt.equals("-") ? 0 : MT); learn(c, i.path.isEmpty() ? "words" : i.name, d); c.getSharedPreferences("mo", 0).edit().putInt("dest_last", d).apply(); }      // only what really arrived teaches – an Undo never does
                Agent.missed(c, i.mo.equals("E") || i.mt.equals("E"));
            }
            tidy(c);
        }
    }
    /** Things a tool did not take: they show on the logo and in one quiet line until he looked after them. */
    static int bad(Context c) { int n = 0; for (I i : all(c)) if (i.mo.equals("E") || i.mt.equals("E")) n++; return n; }
    /** The tool answered, but not now (maintenance, too many at once): tried a few times by itself, then said plainly. */
    static final class Busy extends IOException { Busy(String m) { super(m); } }
    /** The line was never there, so nothing can have arrived. */
    private static boolean noLine(IOException e) { return e instanceof java.net.UnknownHostException || e instanceof java.net.ConnectException || e instanceof java.net.NoRouteToHostException; }
    private static void save(Context c, I i) { put(c, i); }
    private static File words(Context c, I i) throws IOException { String a = i.text.replaceAll("\\s+", " ").trim().replaceAll("[\\\\/:*?\"<>|';=]", " "); File f = new File(dir(c), "NOTE " + (a.length() > 40 ? a.substring(0, 40).trim() : a) + ".txt"); FileOutputStream o = new FileOutputStream(f); o.write((i.text + "\n").getBytes("UTF-8")); o.close(); return f; }

    /** Taken back from the tools it reached. Returns what is left to say ("" = everything is back). Never on the main thread. */
    static String back(Context c, String id) {
        synchronized (RUN) { I i = one(c, id); if (i == null) return ""; StringBuilder s = new StringBuilder(); if (i.mo.equals("W") && !i.moTry) i.mo = "-"; if (i.mt.equals("W") && !i.mtTry) i.mt = "-";
            if (i.mo.equals("W")) { i.mo = "-"; s.append("MoreOrderz: the line broke while it was going – please look in “To place” whether it is there. "); }      // it stops here in any case
            if (i.mt.equals("W")) { try { JSONObject r = MyTool.back(c, i.sha, i.kind, MyTool.head(i.order, i.kind, i.note), i.id); if (!r.optBoolean("ok") && !r.optBoolean("unknown")) s.append("MY TOOL: ").append(r.optString("error", "it stays")).append(' '); } catch (Exception e) { s.append("MY TOOL: the line broke while it was going – please look in its Inbox whether it is there. "); } i.mt = "-"; }
            if (i.mo.equals("S")) { if (i.again) s.append("MoreOrderz had this file already before, so it stays there. "); else try { Door.back(c, i.moId); i.mo = "B"; } catch (IOException e) { s.append("MoreOrderz: no internet – try again. "); } catch (Exception e) { s.append("MoreOrderz: ").append(Door.why(e)).append(' '); } }
            if (i.mt.equals("S")) { try { JSONObject r = MyTool.back(c, i.sha, i.kind, MyTool.head(i.order, i.kind, i.note), i.id); if (r.optBoolean("ok")) i.mt = "B"; else s.append("MY TOOL: ").append(r.optString("error", "it stays")).append(' '); } catch (IOException e) { s.append("MY TOOL: no internet – try again. "); } catch (Exception e) { s.append("MY TOOL: it stays. "); } }
            i.due = 0; if (!i.arrived()) { c.getSharedPreferences("dest", 0).edit().remove(like(i.name)).apply(); Tray.again(c, i, true); } put(c, i); Log.e(c, "out_back", s.length() == 0, s.toString()); return s.toString().trim(); }
    }
    /** What is finished goes from the phone after 7 days (the original in WhatsApp is never touched). */
    private static void tidy(Context c) { synchronized (LOCK) { List<I> l = all(c); boolean ch = false; for (int k = l.size() - 1; k >= 0; k--) { I i = l.get(k); if (i.open() || System.currentTimeMillis() - i.at < (i.mo.equals("E") || i.mt.equals("E") ? 90 : 7) * 86400000L) continue; l.remove(k); ch = true; if (!i.path.isEmpty()) drop(new File(i.path)); } if (ch) keep(c, l);
        java.util.Set<String> used = new java.util.HashSet<String>(); for (I i : l) if (!i.path.isEmpty()) used.add(new File(i.path).getParent()); File[] fs = dir(c).listFiles(); if (fs != null) for (File d : fs) if (d.isDirectory() && !used.contains(d.getPath()) && System.currentTimeMillis() - d.lastModified() > 86400000L) { File[] in = d.listFiles(); if (in != null) for (File x : in) x.delete(); d.delete(); } } }      // copies of things he did not send

    // ---------- where should it go? his own last choice for papers named like this, else what the name says ----------
    /** "Invoice WAP-0953 (2).pdf" → "invoice wap .pdf"; names a phone makes itself teach nothing. */
    static String like(String name) { String n = name.toLowerCase(); int d = n.lastIndexOf('.'); String e = d > 0 ? n.substring(d) : "", b = (d > 0 ? n.substring(0, d) : n).replaceAll("[\\d_\\-.,()\\[\\]#+]+", " ").replaceAll("\\s+", " ").trim(); return b.length() < 4 || b.matches("(img|doc|vid|image|photo|picture|screenshot|screen|scan|file|document|words)( wa)?.{0,3}") ? "" : b + " " + e; }
    static int dest(Context c, String name, String text) { if (!MyTool.open(c)) return MO; String k = like(name); int d = k.isEmpty() ? 0 : c.getSharedPreferences("dest", 0).getInt(k, 0); if (d > 0) return d; return kind(name + " " + (text == null ? "" : text)) > 0 || (name + text).matches("(?s).*[\\u4e00-\\u9fff]{2,}.*") ? MO | MT : c.getSharedPreferences("mo", 0).getInt("dest_last", MO); }
    static void learn(Context c, String name, int dest) { String k = like(name); if (!k.isEmpty()) c.getSharedPreferences("dest", 0).edit().putInt(k, dest).apply(); }
    /** The place in MyTool.KINDS. */
    /** The file's own name first; a name that says nothing ("IMG_123.pdf") → what the phone read in it. */
    static int kind(String name, String read) { int k = kind(name); return k > 0 ? k : kind(read); }
    static int kind(String s) { s = s.toLowerCase(); return s.matches("(?s).*(packing|装箱).*") ? 3 : s.matches("(?s).*(inspection|\\bqc\\b|验货).*") ? 4 : s.matches("(?s).*(freight|shipping|shipment|tracking|booking|\\bbl\\b|waybill|\\bcbm\\b|运单|物流|货物).*") ? 5 : s.matches("(?s).*(receipt|\\btt\\b|payment|paid|swift|水单).*") ? 1 : s.matches("(?s).*(invoice|proforma|\\bpi\\b|\\bci\\b|发票).*") ? 2 : s.matches("(?s).*(quotation|quote|price list|报价).*") ? 7 : s.matches("(?s).*(specification|product info).*") ? 6 : 0; }
    static String to(int d) { return d == 3 ? "MoreOrderz and MY TOOL" : d == 2 ? "MY TOOL" : "MoreOrderz"; }
}
