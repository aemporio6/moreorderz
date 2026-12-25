package com.moreorderz.capture;

import android.app.Activity;
import android.content.ClipData;
import android.content.ClipboardManager;
import android.content.Intent;
import android.graphics.Color;
import android.net.Uri;
import android.os.Bundle;
import android.view.View;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.TextView;

/** Once: MY TOOL is joined to this agent with the code MY TOOL itself gives (Connect this phone › Copy the code). MY TOOL Basket keeps working beside it. */
public class Link extends Activity {
    private LinearLayout l; private TextView say; private boolean busy;
    @Override protected void onCreate(Bundle b) { super.onCreate(b); setTitle("Connect MY TOOL"); l = new LinearLayout(this); l.setOrientation(LinearLayout.VERTICAL); int p = (int) (20 * getResources().getDisplayMetrics().density); l.setPadding(p, p, p, p); l.setBackgroundColor(Color.WHITE); ScrollView s = new ScrollView(this); s.setBackgroundColor(Color.WHITE); s.addView(l); setContentView(s); draw(); }
    private void draw() { l.removeAllViews(); final boolean on = MyTool.open(this); SendTo.text(l, on ? "✓ MY TOOL is connected" : "Connect MY TOOL (once)", 22, "#0F766E", true);
        if (on) { int n = MyTool.orders(this).size(); SendTo.text(l, "Now everything you send asks: MoreOrderz, MY TOOL or both." + (n > 0 ? "\n" + n + " open orders are known here." : ""), 16, "#1F2933", false);
            SendTo.btn(l, "Done", true, new View.OnClickListener() { public void onClick(View v) { finish(); } }); SendTo.btn(l, "Disconnect MY TOOL from this agent", false, new View.OnClickListener() { public void onClick(View v) { MyTool.close(Link.this); draw(); } }); return; }
        SendTo.text(l, "1. Press “Open MY TOOL” and sign in as the Owner.\n2. It asks “Connect this phone?” – press “Yes, connect”.\n3. Press “Copy the code” there (not the big button).\n4. Come back here and press “I copied it”.", 16, "#1F2933", false);
        SendTo.btn(l, "Open MY TOOL", true, new View.OnClickListener() { public void onClick(View v) { try { startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(getString(R.string.mytool_url) + "/?helper=connect")).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)); } catch (Exception e) { } } });
        SendTo.btn(l, "I copied it", true, new View.OnClickListener() { public void onClick(View v) { paste(); } }); say = SendTo.text(l, "", 15, "#8A5A00", false); }
    private void paste() { if (busy) return; String t = ""; final ClipboardManager cm = (ClipboardManager) getSystemService(CLIPBOARD_SERVICE); try { t = String.valueOf(cm.getPrimaryClip().getItemAt(0).coerceToText(this)); } catch (Exception e) { } final String code = t; busy = true; say.setText("Checking…");
        new Thread(new Runnable() { public void run() { final String err = MyTool.connect(Link.this, code); Log.e(Link.this, "mytool_connect", err == null, err == null ? "" : err); runOnUiThread(new Runnable() { public void run() { busy = false; if (err != null) { say.setText(err); return; } try { cm.setPrimaryClip(ClipData.newPlainText("", "")); } catch (Exception e) { } draw(); } }); } }).start(); }
    @Override protected void onResume() { super.onResume(); Agent.cover(Link.this, true); }
    @Override protected void onPause() { Agent.cover(Link.this, false); super.onPause(); }
}
