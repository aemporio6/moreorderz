package com.moreorderz.capture;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;

/** The agent comes back by itself after the phone restarts (when it was on). */
public class Boot extends BroadcastReceiver {
    @Override public void onReceive(Context c, Intent i) { if (c.getSharedPreferences("mo", 0).getBoolean("on", false)) Start.startAgent(c); }
}
