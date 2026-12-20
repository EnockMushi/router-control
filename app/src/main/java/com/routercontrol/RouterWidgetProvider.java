package com.routercontrol;

import android.app.PendingIntent;
import android.appwidget.AppWidgetManager;
import android.appwidget.AppWidgetProvider;
import android.content.ComponentName;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.os.Bundle;
import android.widget.RemoteViews;

public class RouterWidgetProvider extends AppWidgetProvider {

    public static final String PREFS = "router_control_widget";
    public static final String ACTION_REFRESH = "com.routercontrol.WIDGET_REFRESH";

    @Override
    public void onUpdate(Context context, AppWidgetManager appWidgetManager, int[] appWidgetIds) {
        for (int appWidgetId : appWidgetIds) {
            updateAppWidget(context, appWidgetManager, appWidgetId);
        }
    }

    @Override
    public void onAppWidgetOptionsChanged(Context context, AppWidgetManager appWidgetManager, int appWidgetId, Bundle newOptions) {
        updateAppWidget(context, appWidgetManager, appWidgetId);
    }

    @Override
    public void onReceive(Context context, Intent intent) {
        super.onReceive(context, intent);
        if (ACTION_REFRESH.equals(intent.getAction())) {
            AppWidgetManager mgr = AppWidgetManager.getInstance(context);
            int[] ids = mgr.getAppWidgetIds(new ComponentName(context, RouterWidgetProvider.class));
            for (int id : ids) updateAppWidget(context, mgr, id);
        }
    }

    public static void updateAll(Context context) {
        AppWidgetManager mgr = AppWidgetManager.getInstance(context);
        int[] ids = mgr.getAppWidgetIds(new ComponentName(context, RouterWidgetProvider.class));
        for (int id : ids) updateAppWidget(context, mgr, id);
    }

    static void updateAppWidget(Context context, AppWidgetManager appWidgetManager, int appWidgetId) {
        SharedPreferences prefs = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
        String total = prefs.getString("total", "0");
        String online = prefs.getString("online", "0");
        String blocked = prefs.getString("blocked", "0");
        String allowed = prefs.getString("allowed", "0");
        String updated = prefs.getString("updated", "Tap to open Router Control");

        Bundle opts = appWidgetManager.getAppWidgetOptions(appWidgetId);
        int minW = opts != null ? opts.getInt(AppWidgetManager.OPTION_APPWIDGET_MIN_WIDTH) : 0;
        int minH = opts != null ? opts.getInt(AppWidgetManager.OPTION_APPWIDGET_MIN_HEIGHT) : 0;
        boolean compact = (minW > 0 && minW < 220) || (minH > 0 && minH < 120);
        int layout = compact ? R.layout.widget_router_small : R.layout.widget_router;

        RemoteViews views = new RemoteViews(context.getPackageName(), layout);
        views.setTextViewText(R.id.widget_title, "Router Control");
        try { views.setTextViewText(R.id.widget_sub, "Live network status"); } catch (Exception ignored) {}
        views.setTextViewText(R.id.widget_online, online);
        views.setTextViewText(R.id.widget_allowed, allowed);
        views.setTextViewText(R.id.widget_blocked, blocked);
        views.setTextViewText(R.id.widget_updated, updated);

        Intent intent = new Intent(context, MainActivity.class);
        intent.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        int flags = PendingIntent.FLAG_UPDATE_CURRENT;
        if (android.os.Build.VERSION.SDK_INT >= 23) flags |= PendingIntent.FLAG_IMMUTABLE;
        PendingIntent pi = PendingIntent.getActivity(context, 0, intent, flags);
        views.setOnClickPendingIntent(R.id.widget_root, pi);

        appWidgetManager.updateAppWidget(appWidgetId, views);
    }
}