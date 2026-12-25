package com.moreorderz.capture;

import android.app.Activity;
import android.content.Context;
import android.content.Intent;
import android.graphics.Bitmap;
import android.graphics.PixelFormat;
import android.hardware.display.DisplayManager;
import android.hardware.display.VirtualDisplay;
import android.media.Image;
import android.media.ImageReader;
import android.media.projection.MediaProjection;
import android.media.projection.MediaProjectionManager;
import android.net.Uri;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.util.DisplayMetrics;
import java.io.File;
import java.io.FileOutputStream;
import java.nio.ByteBuffer;

/**
 * Owner 05-12 03:18: "📸 This screen" – whatever is on the screen right now (a WhatsApp picture, a PDF page, a report) is taken as a picture
 * WITHOUT depending on that app's buttons; Android asks "Start now" once; then the small window opens straight in the picture editor.
 */
public class Shot extends Activity {
    private MediaProjection mp; private VirtualDisplay vd; private ImageReader ir; private boolean done;
    private final Handler h = new Handler(Looper.getMainLooper());

    @Override protected void onCreate(Bundle b) {
        super.onCreate(b); Agent.cover(Shot.this, true);
        MediaProjectionManager m = (MediaProjectionManager) getSystemService(Context.MEDIA_PROJECTION_SERVICE);
        Log.e(this, "shot_ask", true, ""); startActivityForResult(m.createScreenCaptureIntent(), 9);
    }

    @Override protected void onActivityResult(int req, int res, Intent data) {
        if (req != 9 || res != RESULT_OK || data == null) { Log.e(this, "shot_result", false, "Start now not pressed (result " + res + ")"); Agent.cover(Shot.this, false); finish(); return; }
        final MediaProjectionManager m = (MediaProjectionManager) getSystemService(Context.MEDIA_PROJECTION_SERVICE);
        try { mp = m.getMediaProjection(res, data); } catch (Exception e) { Log.e(this, "shot_result", false, "projection: " + e); finishWith(null); return; }
        final DisplayMetrics dm = new DisplayMetrics(); getWindowManager().getDefaultDisplay().getRealMetrics(dm);
        final int w = dm.widthPixels, hgt = dm.heightPixels;
        h.postDelayed(new Runnable() { public void run() {      // a moment for Android's question to go away – it must not be in the picture
            ir = ImageReader.newInstance(w, hgt, PixelFormat.RGBA_8888, 2);
            ir.setOnImageAvailableListener(new ImageReader.OnImageAvailableListener() { public void onImageAvailable(ImageReader r) {
                if (done) return; Image im = null;
                try { im = r.acquireLatestImage(); if (im == null) return; done = true;
                    Image.Plane p = im.getPlanes()[0]; ByteBuffer buf = p.getBuffer(); int ps = p.getPixelStride(), rs = p.getRowStride();
                    Bitmap bm = Bitmap.createBitmap(w + (rs - ps * w) / ps, hgt, Bitmap.Config.ARGB_8888); bm.copyPixelsFromBuffer(buf);
                    Bitmap crop = Bitmap.createBitmap(bm, 0, 0, w, hgt);
                    File f = new File(getCacheDir(), "screen.jpg"); FileOutputStream o = new FileOutputStream(f); crop.compress(Bitmap.CompressFormat.JPEG, 90, o); o.close();
                    Log.e(Shot.this, "shot_result", true, w + "x" + hgt + " " + f.length() + " bytes"); finishWith(Uri.fromFile(f));
                } catch (Exception e) { Log.e(Shot.this, "shot_result", false, String.valueOf(e)); finishWith(null); } finally { if (im != null) im.close(); }
            } }, h);
            try { vd = mp.createVirtualDisplay("mo-screen", w, hgt, dm.densityDpi, DisplayManager.VIRTUAL_DISPLAY_FLAG_AUTO_MIRROR, ir.getSurface(), null, h); } catch (Exception e) { Log.e(Shot.this, "shot_result", false, "display: " + e); finishWith(null); }
            h.postDelayed(new Runnable() { public void run() { if (!done) { done = true; Log.e(Shot.this, "shot_result", false, "no picture came in 4 s"); finishWith(null); } } }, 4000);
        } }, 450);
    }

    private void finishWith(final Uri u) {
        h.post(new Runnable() { public void run() {
            try { if (vd != null) vd.release(); if (mp != null) mp.stop(); if (ir != null) ir.close(); } catch (Exception e) { }
            if (u != null && getIntent().getBooleanExtra("tray", false)) { Agent.cover(Shot.this, false); Tray.take(Shot.this, u, "Screen " + new java.text.SimpleDateFormat("dd-MM-yyyy HH.mm.ss", java.util.Locale.ENGLISH).format(new java.util.Date()) + ".jpg", "image/jpeg", "Screen", "", null); }
            else if (u != null) startActivity(new Intent(Shot.this, SendTo.class).setAction(Go.SHOT).setData(u).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK));
            else Agent.cover(Shot.this, false);
            finish(); } });
    }
}
