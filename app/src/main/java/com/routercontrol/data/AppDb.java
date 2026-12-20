package com.routercontrol.data;

import android.content.ContentValues;
import android.content.Context;
import android.database.Cursor;
import android.database.sqlite.SQLiteDatabase;
import android.database.sqlite.SQLiteOpenHelper;

import java.util.ArrayList;
import java.util.HashMap;
import java.util.List;
import java.util.Map;

public class AppDb extends SQLiteOpenHelper {
    private static final String DB_NAME = "router_control.db";
    private static final int DB_VER = 1;

    public AppDb(Context ctx) { super(ctx, DB_NAME, null, DB_VER); }

    @Override
    public void onCreate(SQLiteDatabase db) {
        db.execSQL("CREATE TABLE devices (id TEXT PRIMARY KEY, name TEXT, hostname TEXT, mac TEXT, ip TEXT, type TEXT, online INTEGER DEFAULT 0, blocked INTEGER DEFAULT 0, blocked_reason TEXT, blocked_at TEXT, first_seen TEXT, last_seen TEXT, raw_json TEXT)");
        db.execSQL("CREATE TABLE timers (id TEXT PRIMARY KEY, device_id TEXT, action TEXT, run_at TEXT, status TEXT, reason TEXT, created_at TEXT, executed_at TEXT, error TEXT)");
        db.execSQL("CREATE TABLE logs (id INTEGER PRIMARY KEY AUTOINCREMENT, at TEXT, level TEXT, event TEXT, message TEXT, device_id TEXT, timer_id TEXT, meta_json TEXT)");
        db.execSQL("CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)");
    }

    @Override
    public void onUpgrade(SQLiteDatabase db, int oldVersion, int newVersion) { }

    public void setSetting(String key, String value) {
        SQLiteDatabase db = getWritableDatabase();
        ContentValues cv = new ContentValues();
        cv.put("key", key); cv.put("value", value);
        db.insertWithOnConflict("settings", null, cv, SQLiteDatabase.CONFLICT_REPLACE);
    }
    public String getSetting(String key, String def) {
        SQLiteDatabase db = getReadableDatabase();
        Cursor c = db.rawQuery("SELECT value FROM settings WHERE key=?", new String[]{key});
        try { if (c.moveToFirst()) return c.getString(0); } finally { c.close(); }
        return def;
    }
    public Map<String,String> getAllSettings() {
        Map<String,String> out = new HashMap<>();
        SQLiteDatabase db = getReadableDatabase();
        Cursor c = db.rawQuery("SELECT key,value FROM settings", null);
        try { while (c.moveToNext()) out.put(c.getString(0), c.getString(1)); } finally { c.close(); }
        return out;
    }

    public void upsertDevice(ContentValues cv) {
        SQLiteDatabase db = getWritableDatabase();
        db.insertWithOnConflict("devices", null, cv, SQLiteDatabase.CONFLICT_REPLACE);
    }
    public List<Map<String,String>> listDevices() {
        List<Map<String,String>> out = new ArrayList<>();
        SQLiteDatabase db = getReadableDatabase();
        Cursor c = db.rawQuery("SELECT * FROM devices ORDER BY blocked DESC, online DESC, name ASC", null);
        try {
            while (c.moveToNext()) {
                Map<String,String> m = new HashMap<>();
                for (String col : c.getColumnNames()) {
                    int i = c.getColumnIndex(col);
                    m.put(col, c.isNull(i) ? "" : c.getString(i));
                }
                out.add(m);
            }
        } finally { c.close(); }
        return out;
    }
    public Map<String,String> getDevice(String id) {
        SQLiteDatabase db = getReadableDatabase();
        Cursor c = db.rawQuery("SELECT * FROM devices WHERE id=? LIMIT 1", new String[]{id});
        try {
            if (c.moveToFirst()) {
                Map<String,String> m = new HashMap<>();
                for (String col : c.getColumnNames()) { int i=c.getColumnIndex(col); m.put(col, c.isNull(i)?"":c.getString(i)); }
                return m;
            }
        } finally { c.close(); }
        return null;
    }
    public void deleteDevice(String id) {
        SQLiteDatabase db = getWritableDatabase();
        db.delete("timers", "device_id=?", new String[]{id});
        db.delete("devices", "id=?", new String[]{id});
    }

    public void insertTimer(ContentValues cv) { getWritableDatabase().insertWithOnConflict("timers", null, cv, SQLiteDatabase.CONFLICT_REPLACE); }
    public List<Map<String,String>> listTimers() {
        List<Map<String,String>> out = new ArrayList<>();
        Cursor c = getReadableDatabase().rawQuery("SELECT t.*, d.name as device_name FROM timers t LEFT JOIN devices d ON d.id=t.device_id ORDER BY CASE WHEN t.status='pending' THEN 0 ELSE 1 END, t.run_at DESC LIMIT 300", null);
        try { while (c.moveToNext()) { Map<String,String> m=new HashMap<>(); for(String col:c.getColumnNames()){int i=c.getColumnIndex(col); m.put(col,c.isNull(i)?"":c.getString(i));} out.add(m);} } finally { c.close(); }
        return out;
    }
    public void updateTimerStatus(String id, String status, String error, String executedAt) {
        ContentValues cv = new ContentValues(); cv.put("status", status); cv.put("error", error); cv.put("executed_at", executedAt);
        getWritableDatabase().update("timers", cv, "id=?", new String[]{id});
    }
    public void deleteTimer(String id){ getWritableDatabase().delete("timers","id=?", new String[]{id}); }
    public List<Map<String,String>> pendingDueTimers(String nowUtcSql){
        List<Map<String,String>> out=new ArrayList<>();
        Cursor c=getReadableDatabase().rawQuery("SELECT * FROM timers WHERE status='pending' AND run_at <= ? ORDER BY run_at ASC", new String[]{nowUtcSql});
        try { while(c.moveToNext()){ Map<String,String> m=new HashMap<>(); for(String col:c.getColumnNames()){int i=c.getColumnIndex(col); m.put(col,c.isNull(i)?"":c.getString(i));} out.add(m);} } finally { c.close(); }
        return out;
    }

    public void log(String level, String event, String message, String deviceId, String timerId) {
        ContentValues cv = new ContentValues();
        cv.put("at", String.valueOf(System.currentTimeMillis()));
        cv.put("level", level); cv.put("event", event); cv.put("message", message);
        cv.put("device_id", deviceId); cv.put("timer_id", timerId);
        getWritableDatabase().insert("logs", null, cv);
    }
    public List<Map<String,String>> listLogs(int limit) {
        List<Map<String,String>> out=new ArrayList<>();
        Cursor c=getReadableDatabase().rawQuery("SELECT * FROM logs ORDER BY id DESC LIMIT ?", new String[]{String.valueOf(limit)});
        try { while(c.moveToNext()){ Map<String,String> m=new HashMap<>(); for(String col:c.getColumnNames()){int i=c.getColumnIndex(col); m.put(col,c.isNull(i)?"":c.getString(i));} out.add(m);} } finally { c.close(); }
        return out;
    }
}
