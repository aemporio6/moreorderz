package com.moreorderz.fakechat;

import android.app.Activity;
import android.os.Bundle;
import android.view.View;
import android.widget.ImageButton;
import android.widget.LinearLayout;
import android.widget.TextView;

public class Chat extends Activity {
    @Override protected void onCreate(Bundle b) { super.onCreate(b); final LinearLayout l = new LinearLayout(this); l.setOrientation(LinearLayout.VERTICAL); l.setPadding(200, 500, 20, 20);
        final LinearLayout top = new LinearLayout(this); ImageButton more = new ImageButton(this); more.setImageResource(android.R.drawable.ic_menu_more); more.setContentDescription("More options"); top.addView(more); l.addView(top);
        LinearLayout row = new LinearLayout(this); final TextView f = new TextView(this); f.setText("Made up invoice 1.pdf"); f.setTextSize(20); f.setPadding(20, 40, 20, 40); row.addView(f); ImageButton fw = new ImageButton(this); fw.setImageResource(android.R.drawable.ic_menu_more); fw.setContentDescription("Forward"); row.addView(fw); l.addView(row);
        f.setOnLongClickListener(new View.OnLongClickListener() { public boolean onLongClick(View v) { if (top.getChildCount() == 1) { ImageButton d = new ImageButton(Chat.this); d.setImageResource(android.R.drawable.ic_menu_more); d.setContentDescription("Delete"); top.addView(d); } return true; } });
        TextView t = new TextView(this); t.setText("OrderNumber77"); t.setTextSize(24); t.setTextIsSelectable(true); t.setPadding(20, 60, 20, 60); l.addView(t); setContentView(l); }
}
