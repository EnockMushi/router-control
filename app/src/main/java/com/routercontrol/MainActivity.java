package com.routercontrol;

import android.app.Activity;
import android.app.AlertDialog;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.content.ContentValues;
import android.content.Context;
import android.content.SharedPreferences;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.text.InputType;
import android.view.View;
import android.widget.ArrayAdapter;
import android.widget.Button;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.ListView;
import android.widget.ScrollView;
import android.widget.TextView;
import android.widget.Toast;

import com.routercontrol.data.AppDb;
import com.routercontrol.data.RouterClient;

import java.text.DateFormat;
import java.util.ArrayList;
import java.util.Date;
import java.util.HashMap;
import java.util.HashSet;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Set;
import java.util.TimeZone;
import java.util.UUID;

public class MainActivity extends Activity {

    private static final String CHANNEL_ID = "routercontrol_alerts";
    private AppDb db;
    private RouterClient router;
    private ListView listView;
    private ScrollView settingsView;
    private TextView subtitle, statusLine;
    private EditText inpSearch;
    private View devicesToolbar, timersToolbar, bulkBar;
    private final Handler handler = new Handler(Looper.getMainLooper());
    private List<Map<String,String>> devices = new ArrayList<Map<String,String>>();
    private List<Map<String,String>> timers = new ArrayList<Map<String,String>>();
    private List<Map<String,String>> logs = new ArrayList<Map<String,String>>();
    private Set<String> knownIds = new HashSet<String>();
    private Set<String> selectedIds = new HashSet<String>();
    private boolean selectionMode = false;
    private boolean primed = false;
    private String currentTab = "devices";
    private String filter = "all";
    private final Runnable poller = new Runnable() {
        @Override public void run() {
            refreshDevicesSilently();
            runDueTimers();
            handler.postDelayed(this, 15000);
        }
    };

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        setContentView(R.layout.activity_main);
        db = new AppDb(this);
        router = new RouterClient(this, db);
        ensureDefaults();
        createNotificationChannel();
        requestNotificationPermission();

        listView = findViewById(R.id.listView);
        settingsView = findViewById(R.id.settingsView);
        Button btnDevices = findViewById(R.id.btnDevices);
        Button btnTimers = findViewById(R.id.btnTimers);
        Button btnActivity = findViewById(R.id.btnActivity);
        Button btnSettings = findViewById(R.id.btnSettings);
        subtitle = findViewById(R.id.subtitle);
        statusLine = findViewById(R.id.statusLine);
        inpSearch = findViewById(R.id.inpSearch);
        devicesToolbar = findViewById(R.id.devicesToolbar);
        timersToolbar = findViewById(R.id.timersToolbar);
        bulkBar = findViewById(R.id.bulkBar);

        btnDevices.setOnClickListener(v -> showTab("devices"));
        btnTimers.setOnClickListener(v -> showTab("timers"));
        btnActivity.setOnClickListener(v -> showTab("activity"));
        btnSettings.setOnClickListener(v -> showTab("settings"));

        findViewById(R.id.btnSaveSettings).setOnClickListener(v -> saveSettings());
        findViewById(R.id.btnRefresh).setOnClickListener(v -> refreshDevices(true));
        findViewById(R.id.btnRefreshQuick).setOnClickListener(v -> refreshDevices(true));
        findViewById(R.id.btnBlockAll).setOnClickListener(v -> blockAll(true));
        findViewById(R.id.btnUnblockAll).setOnClickListener(v -> blockAll(false));
        findViewById(R.id.btnFilterAll).setOnClickListener(v -> { filter="all"; styleFilters(); renderDevices(); });
        findViewById(R.id.btnFilterOnline).setOnClickListener(v -> { filter="online"; styleFilters(); renderDevices(); });
        findViewById(R.id.btnFilterBlocked).setOnClickListener(v -> { filter="blocked"; styleFilters(); renderDevices(); });
        findViewById(R.id.btnAddTimer).setOnClickListener(v -> showAddTimerDialog(null));
        findViewById(R.id.btnSelectAll).setOnClickListener(v -> { for (Map<String,String> d : getFilteredDevices()) selectedIds.add(val(d,"id","")); renderDevices(); });
        findViewById(R.id.btnDeleteSelected).setOnClickListener(v -> confirmDeleteSelected());
        findViewById(R.id.btnCancelSelect).setOnClickListener(v -> { selectionMode=false; selectedIds.clear(); renderDevices(); });

        inpSearch.addTextChangedListener(new android.text.TextWatcher() {
            public void beforeTextChanged(CharSequence s,int a,int b,int c){} public void onTextChanged(CharSequence s,int a,int b,int c){}
            public void afterTextChanged(android.text.Editable s){ if("devices".equals(currentTab)) renderDevices(); }
        });

        listView.setOnItemClickListener((parent, view, position, id) -> {
            if ("devices".equals(currentTab)) {
                List<Map<String,String>> shown = getFilteredDevices();
                if (position < 0 || position >= shown.size()) return;
                Map<String,String> d = shown.get(position);
                if (selectionMode) { toggleSelect(d); return; }
                showDeviceActions(d);
            } else if ("timers".equals(currentTab)) {
                if (position >= 0 && position < timers.size()) showTimerActions(timers.get(position));
            }
        });
        listView.setOnItemLongClickListener((parent, view, position, id) -> {
            if (!"devices".equals(currentTab)) return false;
            List<Map<String,String>> shown = getFilteredDevices();
            if (position < 0 || position >= shown.size()) return false;
            selectionMode = true;
            toggleSelect(shown.get(position));
            return true;
        });

        loadSettingsIntoForm();
        showTab("devices");
        refreshDevices(false);
        handler.postDelayed(poller, 15000);
    }

    @Override protected void onDestroy() { super.onDestroy(); handler.removeCallbacks(poller); }

    private void ensureDefaults() {
        Map<String,String> s = db.getAllSettings();
        if (s.get("mode") == null) db.setSetting("mode","tozed");
        if (s.get("routerUrl") == null) db.setSetting("routerUrl","http://192.168.1.1");
        if (s.get("username") == null) db.setSetting("username","admin");
        if (s.get("siteName") == null) db.setSetting("siteName","My Network");
    }

    private void showTab(String tab) {
        currentTab = tab;
        settingsView.setVisibility("settings".equals(tab) ? View.VISIBLE : View.GONE);
        listView.setVisibility("settings".equals(tab) ? View.GONE : View.VISIBLE);
        devicesToolbar.setVisibility("devices".equals(tab) ? View.VISIBLE : View.GONE);
        timersToolbar.setVisibility("timers".equals(tab) ? View.VISIBLE : View.GONE);
        styleTab(R.id.btnDevices, "devices".equals(tab));
        styleTab(R.id.btnTimers, "timers".equals(tab));
        styleTab(R.id.btnActivity, "activity".equals(tab));
        styleTab(R.id.btnSettings, "settings".equals(tab));
        if ("devices".equals(tab)) { loadDevicesFromDb(); renderDevices(); subtitle.setText("Control and monitor connected devices"); }
        else if ("timers".equals(tab)) { loadTimers(); renderTimers(); subtitle.setText("Scheduled block / unblock timers"); }
        else if ("activity".equals(tab)) { loadLogs(); renderLogs(); subtitle.setText("Recent activity and events"); }
        else { subtitle.setText("Router connection & app settings"); }
    }

    private void styleTab(int id, boolean active) {
        Button b = findViewById(id);
        if (b == null) return;
        b.setBackgroundTintList(android.content.res.ColorStateList.valueOf(active ? 0xFF1A7A66 : 0xFFDCEFEB));
        b.setTextColor(active ? 0xFFFFFFFF : 0xFF145247);
    }

    private void toggleSelect(Map<String,String> d) {
        String id = val(d,"id","");
        if (id.isEmpty()) return;
        if (selectedIds.contains(id)) selectedIds.remove(id); else selectedIds.add(id);
        if (selectedIds.isEmpty()) selectionMode = false;
        renderDevices();
    }

    private void confirmDeleteSelected() {
        if (selectedIds.isEmpty()) { toast("No devices selected"); return; }
        final List<String> ids = new ArrayList<String>(selectedIds);
        new AlertDialog.Builder(this).setTitle("Delete selected")
            .setMessage("Delete " + ids.size() + " selected device(s)?")
            .setPositiveButton("Delete", (d,w) -> {
                for (String id : ids) db.deleteDevice(id);
                selectionMode = false; selectedIds.clear();
                loadDevicesFromDb(); renderDevices(); updateWidget(); toast("Deleted " + ids.size() + " device(s)");
            }).setNegativeButton("Cancel", null).show();
    }

    private void styleFilters() {
        styleFilterBtn(R.id.btnFilterAll, "all".equals(filter));
        styleFilterBtn(R.id.btnFilterOnline, "online".equals(filter));
        styleFilterBtn(R.id.btnFilterBlocked, "blocked".equals(filter));
    }
    private void styleFilterBtn(int id, boolean active) {
        Button b = findViewById(id); if (b==null) return;
        b.setBackgroundTintList(android.content.res.ColorStateList.valueOf(active ? 0xFF1A7A66 : 0xFFE7EFED));
        b.setTextColor(active ? 0xFFFFFFFF : 0xFF145247);
    }

    private void updateStats() {
        int total=0, onlineAllowed=0, blocked=0;
        List<Map<String,String>> all = db.listDevices();
        for (Map<String,String> d : all) {
            if (isRouterDevice(d)) continue;
            total++;
            boolean isBlocked = "1".equals(d.get("blocked"));
            boolean isOnline = "1".equals(d.get("online"));
            if (isBlocked) blocked++;
            if (isOnline && !isBlocked) onlineAllowed++;
        }
        ((TextView)findViewById(R.id.statTotal)).setText(String.valueOf(total));
        ((TextView)findViewById(R.id.statOnline)).setText(String.valueOf(onlineAllowed));
        ((TextView)findViewById(R.id.statBlocked)).setText(String.valueOf(blocked));
        if (statusLine != null) statusLine.setText("Allowed online: " + onlineAllowed + "   •   Blocked: " + blocked + "   •   Total: " + total);
        styleFilters();
    }

    private void blockAll(final boolean block) {
        new Thread(() -> {
            try {
                List<Map<String,String>> all = db.listDevices();
                int n=0;
                for (Map<String,String> d : all) {
                    if (isRouterDevice(d)) continue;
                    String mac = val(d,"mac","");
                    router.reload();
                    try { router.setBlocked(mac, block, block?"blocked-all":"unblocked-all"); } catch(Exception e){ if(!isLocalMode()) throw e; }
                    ContentValues cv = deviceCv(d);
                    cv.put("blocked", block?1:0);
                    cv.put("blocked_reason", block?"blocked-all":"");
                    cv.put("blocked_at", block?RouterClient.nowSql():"");
                    db.upsertDevice(cv);
                    n++;
                }
                final int fn=n;
                runOnUiThread(() -> { toast((block?"Blocked ":"Unblocked ") + fn + " devices"); loadDevicesFromDb(); renderDevices(); updateWidget(); });
            } catch (final Exception e) {
                runOnUiThread(() -> toast("Error: " + e.getMessage()));
            }
        }).start();
    }

    private void loadSettingsIntoForm() {
        Map<String,String> s = db.getAllSettings();
        ((EditText)findViewById(R.id.inpRouterUrl)).setText(val(s,"routerUrl","http://192.168.1.1"));
        ((EditText)findViewById(R.id.inpUser)).setText(val(s,"username","admin"));
        ((EditText)findViewById(R.id.inpPass)).setText(val(s,"password",""));
    }

    private void saveSettings() {
        String url = ((EditText)findViewById(R.id.inpRouterUrl)).getText().toString().trim();
        String user = ((EditText)findViewById(R.id.inpUser)).getText().toString().trim();
        String pass = ((EditText)findViewById(R.id.inpPass)).getText().toString();
        if (url.isEmpty()) url = "http://192.168.1.1";
        db.setSetting("routerUrl", url);
        db.setSetting("username", user);
        db.setSetting("password", pass);
        db.setSetting("mode","tozed");
        router.reload();
        ((TextView)findViewById(R.id.settingsStatus)).setText("Saved. Tap 'Refresh devices from router'.");
        toast("Settings saved");
    }

    private void refreshDevices(final boolean showToast) {
        ((TextView)findViewById(R.id.settingsStatus)).setText("Refreshing...");
        new Thread(() -> {
            try {
                final List<Map<String,String>> fresh = router.fetchDevices();
                runOnUiThread(() -> {
                    mergeAndStore(fresh);
                    loadDevicesFromDb();
                    renderDevices();
                    ((TextView)findViewById(R.id.settingsStatus)).setText("Refreshed " + devices.size() + " devices.");
                    if (showToast) toast("Devices refreshed");
                });
            } catch (final Exception e) {
                runOnUiThread(() -> {
                    ((TextView)findViewById(R.id.settingsStatus)).setText("Error: " + e.getMessage());
                    if (showToast) toast("Refresh failed: " + e.getMessage());
                    loadDevicesFromDb(); renderDevices();
                });
            }
        }).start();
    }

    private void refreshDevicesSilently() {
        new Thread(() -> {
            try {
                final List<Map<String,String>> fresh = router.fetchDevices();
                runOnUiThread(() -> { mergeAndStore(fresh); loadDevicesFromDb(); if("devices".equals(currentTab)) renderDevices(); updateWidget(); });
            } catch (Exception ignored) {}
        }).start();
    }

    private void mergeAndStore(List<Map<String,String>> fresh) {
        Map<String, Map<String,String>> grouped = new HashMap<String, Map<String,String>>();
        List<String> order = new ArrayList<String>();
        for (Map<String,String> d : fresh) {
            String mac = RouterClient.normMac(val(d,"mac",""));
            String hostname = val(d,"hostname","").toLowerCase(Locale.US);
            String name = val(d,"name","").toLowerCase(Locale.US);
            String ip = val(d,"ip","");
            boolean isRouter = ip.equals(getGatewayIp()) || name.contains("router") || hostname.contains("router");
            String key = !mac.isEmpty() ? "mac:"+mac : (!hostname.isEmpty() && !"*".equals(hostname) ? "host:"+hostname : "ip:"+ip);
            String hostKey = (!hostname.isEmpty() && !"*".equals(hostname) && !isIp(hostname)) ? "host:"+hostname : "";
            String found = null;
            if (grouped.containsKey(key)) found = key;
            if (found == null && !hostKey.isEmpty() && grouped.containsKey(hostKey)) found = hostKey;
            if (found == null && isRouter) {
                for (String k : order) { Map<String,String> g=grouped.get(k); if (g!=null && "1".equals(g.get("isRouter"))) { found=k; break; } }
            }
            if (found == null) { found = key; grouped.put(found, new HashMap<String,String>(d)); grouped.get(found).put("macs", mac); grouped.get(found).put("ids", val(d,"id","")); grouped.get(found).put("isRouter", isRouter?"1":"0"); order.add(found); }
            else {
                Map<String,String> g = grouped.get(found);
                if (!mac.isEmpty()) {
                    String macs = val(g,"macs",""); if (!containsToken(macs, mac)) g.put("macs", macs.isEmpty()?mac:macs+","+mac);
                    if (val(g,"mac","").isEmpty()) g.put("mac", mac);
                }
                String ids = val(g,"ids",""); String idv=val(d,"id",""); if(!idv.isEmpty() && !containsToken(ids,idv)) g.put("ids", ids.isEmpty()?idv:ids+","+idv);
                if ("1".equals(d.get("online"))) g.put("online","1");
                if ("1".equals(d.get("blocked"))) g.put("blocked","1");
                if (val(g,"ip","").isEmpty() && !ip.isEmpty()) g.put("ip", ip);
                if ((val(g,"name","").isEmpty() || isIp(val(g,"name","")) || val(g,"name","").equals(val(g,"id",""))) && !val(d,"name","").isEmpty() && !isIp(val(d,"name",""))) g.put("name", d.get("name"));
                if (val(g,"hostname","").isEmpty() && !hostname.isEmpty() && !"*".equals(hostname)) g.put("hostname", hostname);
                if (isRouter) g.put("isRouter","1");
                g.put("id", pickBetterId(g, d));
            }
        }

        List<Map<String,String>> newOnes = new ArrayList<Map<String,String>>();
        Set<String> seen = new HashSet<String>();
        String now = RouterClient.nowSql();
        for (String k : order) {
            Map<String,String> g = grouped.get(k);
            if (g == null) continue;
            String id = val(g,"id", k);
            seen.add(id);
            String ids = val(g,"ids", id);
            for (String part : ids.split(",")) { if (!part.trim().isEmpty()) seen.add(part.trim()); }

            ContentValues cv = new ContentValues();
            cv.put("id", id);
            cv.put("name", val(g,"name", val(g,"ip", id)));
            cv.put("hostname", val(g,"hostname",""));
            cv.put("mac", val(g,"mac",""));
            cv.put("ip", val(g,"ip",""));
            cv.put("type", val(g,"type","device"));
            cv.put("online", "1".equals(g.get("online"))?1:0);
            Map<String,String> existing = db.getDevice(id);
            int blocked = "1".equals(g.get("blocked")) ? 1 : (existing!=null && "1".equals(existing.get("blocked")) ? 1 : 0);
            if (g.containsKey("blocked")) blocked = "1".equals(g.get("blocked")) ? 1 : 0;
            cv.put("blocked", blocked);
            cv.put("blocked_reason", existing!=null?existing.get("blocked_reason"):"");
            cv.put("blocked_at", existing!=null?existing.get("blocked_at"):"");
            cv.put("first_seen", existing!=null?val(existing,"first_seen",now):now);
            cv.put("last_seen", now);
            try {
                org.json.JSONObject raw = new org.json.JSONObject();
                raw.put("macs", val(g,"macs", val(g,"mac","")));
                raw.put("ids", val(g,"ids", id));
                raw.put("isRouter", "1".equals(g.get("isRouter")));
                cv.put("raw_json", raw.toString());
            } catch (Exception ignored) {}
            db.upsertDevice(cv);

            if (primed && existing == null && !"1".equals(g.get("isRouter"))) newOnes.add(g);
        }

        List<Map<String,String>> all = db.listDevices();
        for (Map<String,String> row : all) {
            String id = val(row,"id","");
            if (id.isEmpty()) continue;
            boolean wasSeen = seen.contains(id);
            if (!wasSeen) {
                ContentValues cv = deviceCv(row);
                cv.put("online", 0);
                db.upsertDevice(cv);
            }
        }

        if (!primed) {
            for (Map<String,String> g : grouped.values()) {
                String ids = val(g,"ids", val(g,"id",""));
                for (String part : ids.split(",")) { if(!part.trim().isEmpty()) knownIds.add(part.trim()); }
                knownIds.add(val(g,"id",""));
            }
            primed = true;
        } else {
            for (Map<String,String> n : newOnes) {
                String idv = val(n,"id","");
                if (idv.isEmpty() || knownIds.contains(idv)) continue;
                knownIds.add(idv);
            }
            if (!newOnes.isEmpty()) notifyNewDevices(newOnes);
        }
        knownIds.addAll(seen);
        updateWidget();
    }

    private String pickBetterId(Map<String,String> g, Map<String,String> d){
        String cur = val(g,"id","");
        String dId = val(d,"id",""); String dIp = val(d,"ip",""); String gIp = val(g,"ip","");
        if ((cur.isEmpty() || isIp(cur)) && !dId.isEmpty()) return dId;
        if (gIp.isEmpty() && !dIp.isEmpty()) return dId;
        return cur;
    }

    private void loadDevicesFromDb() {
        List<Map<String,String>> all = db.listDevices();
        List<Map<String,String>> filtered = new ArrayList<Map<String,String>>();
        for (Map<String,String> d : all) {
            if (isRouterDevice(d)) continue;
            filtered.add(d);
        }
        devices = filtered;
    }

    private boolean isRouterDevice(Map<String,String> d) {
        String ip = val(d,"ip","");
        String name = val(d,"name","").toLowerCase(Locale.US);
        String host = val(d,"hostname","").toLowerCase(Locale.US);
        String gw = getGatewayIp();
        if (!ip.isEmpty() && ip.equals(gw)) return true;
        if (name.contains("router") || host.contains("router.gateway")) return true;
        try {
            String raw = val(d,"raw_json",""); if(!raw.isEmpty()){ org.json.JSONObject o=new org.json.JSONObject(raw); if(o.optBoolean("isRouter", false)) return true; }
        } catch(Exception ignored){}
        return false;
    }

    private String getGatewayIp() {
        try {
            String u = db.getSetting("routerUrl","http://192.168.1.1");
            java.net.URI uri = new java.net.URI(u);
            String h = uri.getHost();
            if (h!=null && !h.isEmpty()) return h;
        } catch(Exception ignored){}
        return "192.168.1.1";
    }

    private List<Map<String,String>> getFilteredDevices() {
        String q = inpSearch != null ? inpSearch.getText().toString().trim().toLowerCase(Locale.US) : "";
        List<Map<String,String>> out = new ArrayList<Map<String,String>>();
        for (Map<String,String> d : devices) {
            boolean online = "1".equals(d.get("online"));
            boolean blocked = "1".equals(d.get("blocked"));
            if ("online".equals(filter) && !(online && !blocked)) continue;
            if ("blocked".equals(filter) && !blocked) continue;
            if (!q.isEmpty()) {
                String hay = (val(d,"name","")+" "+val(d,"hostname","")+" "+val(d,"ip","")+" "+val(d,"mac","")+" "+val(d,"id","")).toLowerCase(Locale.US);
                if (!hay.contains(q)) continue;
            }
            out.add(d);
        }
        return out;
    }

    private void renderDevices() {
        List<Map<String,String>> shown = getFilteredDevices();
        List<String> rows = new ArrayList<String>();
        for (Map<String,String> d : shown) {
            String name = val(d,"name", val(d,"ip", val(d,"id","Device")));
            String ip = val(d,"ip","");
            String mac = val(d,"mac","");
            boolean blocked = "1".equals(d.get("blocked"));
            boolean online = "1".equals(d.get("online"));
            String status;
            if (blocked && online) status = "🔴 BLOCKED • currently online";
            else if (blocked) status = "🔴 BLOCKED • offline";
            else if (online) status = "🟢 ONLINE • allowed";
            else status = "⚪ OFFLINE";
            String macs = getMacsForDevice(d);
            String extra = macs.contains(",") ? "  • multi-MAC" : "";
            boolean sel = selectedIds.contains(val(d,"id",""));
            String prefix = selectionMode ? (sel ? "☑  " : "☐  ") : "";
            rows.add(prefix + name + "\n" + status + extra + "\nIP: " + (ip.isEmpty()?"-":ip) + "    MAC: " + (mac.isEmpty()?"-":mac) + "\nTap for actions" + (selectionMode ? " • tap to select" : " • long-press to multi-select"));
        }
        if (rows.isEmpty()) rows.add("No devices found.\nGo to Settings, set router IP/user/pass, then tap Refresh.");
        listView.setAdapter(new ArrayAdapter<String>(this, R.layout.item_device, R.id.item_text, rows));
        bulkBar.setVisibility(selectionMode ? View.VISIBLE : View.GONE);
        updateStats();
        updateWidget();
    }

    private void renderTimers() {
        List<String> rows = new ArrayList<String>();
        for (Map<String,String> t : timers) {
            rows.add(val(t,"action","").toUpperCase(Locale.US) + "  •  " + val(t,"status","") + "\nDevice: " + val(t,"device_name", val(t,"device_id","")) + "\nRun at (UTC): " + val(t,"run_at",""));
        }
        if (rows.isEmpty()) rows.add("No timers.\nTap a device to schedule a block/unblock timer.");
        listView.setAdapter(new ArrayAdapter<String>(this, R.layout.item_device, R.id.item_text, rows));
    }

    private void loadLogs() { logs = db.listLogs(120); }
    private void renderLogs() {
        List<String> rows = new ArrayList<String>();
        for (Map<String,String> l : logs) {
            String at = val(l,"at","");
            String when = at;
            try { long ms = Long.parseLong(at); when = DateFormat.getDateTimeInstance(DateFormat.SHORT, DateFormat.SHORT).format(new Date(ms)); } catch(Exception ignored){}
            rows.add(val(l,"event","event") + "  •  " + val(l,"level","info") + "\n" + val(l,"message","") + "\n" + when);
        }
        if (rows.isEmpty()) rows.add("No activity yet.");
        listView.setAdapter(new ArrayAdapter<String>(this, R.layout.item_device, R.id.item_text, rows));
    }

    private void loadTimers() { timers = db.listTimers(); }

    private void showDeviceActions(final Map<String,String> device) {
        final String name = val(device,"name", val(device,"id","Device"));
        final List<String> macList = parseCsv(getMacsForDevice(device));
        final List<String> idList = parseCsv(getIdsForDevice(device));
        String[] opts = new String[]{"Block now", "Unblock now", "Block for 30 min (auto-unblock)", "Block for 60 min (auto-unblock)", "Custom timer...", "Copy IP", "Copy MAC", "Rename", "Delete"};
        new AlertDialog.Builder(this).setTitle(name)
            .setItems(opts, (dialog, which) -> {
                if (which == 0) pickMacAndAct(device, macList, idList, "block");
                else if (which == 1) pickMacAndAct(device, macList, idList, "unblock");
                else if (which == 2) quickBlockTimer(device, idList, 30);
                else if (which == 3) quickBlockTimer(device, idList, 60);
                else if (which == 4) showTimerDialog(device, idList);
                else if (which == 5) copyText("IP", val(device,"ip",""));
                else if (which == 6) copyText("MAC", val(device,"mac",""));
                else if (which == 7) showRenameDialog(device);
                else if (which == 8) confirmDelete(device, idList);
            }).show();
    }

    private void copyText(String label, String value) {
        if (value == null || value.trim().isEmpty()) { toast("No " + label + " available"); return; }
        android.content.ClipboardManager cm = (android.content.ClipboardManager) getSystemService(Context.CLIPBOARD_SERVICE);
        if (cm != null) { cm.setPrimaryClip(android.content.ClipData.newPlainText(label, value)); toast(label + " copied"); }
    }

    private void quickBlockTimer(final Map<String,String> device, final List<String> ids, final int mins) {
        new Thread(() -> {
            try {
                for (String id : ids) {
                    Map<String,String> row = db.getDevice(id); if (row==null) row=device;
                    String mac = val(row,"mac", val(device,"mac",""));
                    router.reload();
                    try { router.setBlocked(mac, true, "timer"); } catch (Exception e) { if (!isLocalMode()) throw e; }
                    ContentValues cv = deviceCv(row); cv.put("blocked",1); cv.put("blocked_reason", "timer"); cv.put("blocked_at", RouterClient.nowSql()); db.upsertDevice(cv);
                }
                long runAt = System.currentTimeMillis() + (mins * 60L * 1000L);
                for (String id : ids) {
                    ContentValues t = new ContentValues();
                    t.put("id", UUID.randomUUID().toString());
                    t.put("device_id", id);
                    t.put("action", "unblock");
                    t.put("run_at", new java.text.SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US){{setTimeZone(TimeZone.getTimeZone("UTC"));}}.format(new Date(runAt)));
                    t.put("status", "pending");
                    t.put("reason", "Auto-unblock after " + mins + " min");
                    t.put("created_at", RouterClient.nowSql());
                    db.insertTimer(t);
                }
                db.log("info","timer_created","Timer set for "+mins+" min", val(device,"id",""), null);
                runOnUiThread(() -> { toast("Blocked for " + mins + " min"); loadDevicesFromDb(); renderDevices(); loadTimers(); if("timers".equals(currentTab)) renderTimers(); updateWidget(); });
            } catch (final Exception e) {
                runOnUiThread(() -> toast("Error: " + e.getMessage()));
            }
        }).start();
    }

    private void pickMacAndAct(final Map<String,String> device, final List<String> macs, final List<String> ids, final String action) {
        if (macs.size() <= 1) { doBlockUnblock(device, ids, action); return; }
        List<String> options = new ArrayList<String>();
        options.add("All MACs / records");
        for (String m : macs) options.add(m);
        final String[] arr = options.toArray(new String[0]);
        new AlertDialog.Builder(this).setTitle((action.equals("block")?"Block":"Unblock") + " which MAC?")
                .setItems(arr, (d,w) -> {
                    if (w == 0) doBlockUnblock(device, ids, action);
                    else {
                        String chosenMac = arr[w];
                        List<String> chosenIds = new ArrayList<String>();
                        for (String id : ids) { if (id.equalsIgnoreCase(chosenMac)) { chosenIds.add(id); break; } }
                        if (chosenIds.isEmpty()) { chosenIds.add(val(device,"id","")); }
                        Map<String,String> copy = new HashMap<String,String>(device);
                        copy.put("mac", chosenMac);
                        doBlockUnblock(copy, chosenIds, action);
                    }
                }).show();
    }

    private void doBlockUnblock(final Map<String,String> device, final List<String> ids, final String action) {
        final boolean block = "block".equals(action);
        new Thread(() -> {
            try {
                for (String id : ids) {
                    Map<String,String> row = db.getDevice(id);
                    if (row == null) row = device;
                    String mac = val(row, "mac", val(device,"mac",""));
                    if (mac.isEmpty()) mac = val(device,"mac","");
                    router.reload();
                    try { router.setBlocked(mac, block, block?"blocked-by-app":"manual"); } catch (Exception e) {
                        if (!isLocalMode()) throw e;
                    }
                    ContentValues cv = deviceCv(row != null ? row : device);
                    cv.put("blocked", block?1:0);
                    cv.put("blocked_reason", block?"manual":"");
                    cv.put("blocked_at", block?RouterClient.nowSql():"");
                    cv.put("last_seen", RouterClient.nowSql());
                    db.upsertDevice(cv);
                    db.log("info", block?"device_blocked":"device_unblocked", (block?"Blocked ":"Unblocked ") + val(row!=null?row:device,"name",id), id, null);
                }
                runOnUiThread(() -> { toast((block?"Blocked ":"Unblocked ") + val(device,"name","device")); loadDevicesFromDb(); renderDevices(); updateWidget(); });
            } catch (final Exception e) {
                runOnUiThread(() -> toast("Error: " + e.getMessage()));
            }
        }).start();
    }

    private void showAddTimerDialog(final Map<String,String> preselected) {
        final List<Map<String,String>> all = db.listDevices();
        final List<Map<String,String>> devs = new ArrayList<Map<String,String>>();
        for (Map<String,String> d : all) if (!isRouterDevice(d)) devs.add(d);
        if (devs.isEmpty()) { toast("No devices found. Refresh devices first."); return; }
        String[] names = new String[devs.size()];
        int sel = 0;
        for (int i=0;i<devs.size();i++) {
            names[i] = val(devs.get(i),"name", val(devs.get(i),"ip", val(devs.get(i),"id","Device")));
            if (preselected != null && val(devs.get(i),"id","").equals(val(preselected,"id",""))) sel = i;
        }
        final int[] chosen = new int[]{sel};
        new AlertDialog.Builder(this).setTitle("Select device")
            .setSingleChoiceItems(names, sel, (d,w) -> chosen[0]=w)
            .setPositiveButton("Next", (d,w) -> {
                Map<String,String> device = devs.get(chosen[0]);
                List<String> ids = parseCsv(getIdsForDevice(device));
                if (ids.isEmpty()) ids.add(val(device,"id",""));
                showScheduleDialog(device, ids);
            })
            .setNegativeButton("Cancel", null).show();
    }

    private void showScheduleDialog(final Map<String,String> device, final List<String> ids) {
        final String[] actions = new String[]{
                "Block until end time (auto-unblock at end)",
                "Allow until end time (then auto-block at end)",
                "Block at start time (one-time)",
                "Unblock at start time (one-time)"
        };
        final int[] actionIdx = new int[]{0};
        final java.util.Calendar startCal = java.util.Calendar.getInstance();
        startCal.add(java.util.Calendar.MINUTE, 1);
        final java.util.Calendar endCal = java.util.Calendar.getInstance();
        endCal.add(java.util.Calendar.MINUTE, 31);

        ScrollView sv = new ScrollView(this);
        sv.setBackgroundColor(0xFFF6FAF9);
        LinearLayout box = new LinearLayout(this); box.setOrientation(LinearLayout.VERTICAL);
        int p=(int)(16*getResources().getDisplayMetrics().density); box.setPadding(p,p,p,p);
        box.setBackgroundColor(0xFFF6FAF9);

        TextView hint = new TextView(this);
        hint.setText("Device: " + val(device,"name",""));
        hint.setTextColor(0xFF173532); hint.setTextSize(15f); hint.setTypeface(null, android.graphics.Typeface.BOLD);
        box.addView(hint);

        TextView help = new TextView(this);
        help.setText("Choose what should happen. Use calendar/time buttons to pick exact start and end.");
        help.setTextColor(0xFF5F7075); help.setTextSize(12f); help.setPadding(0,8,0,8);
        box.addView(help);

        final Button actionBtn = new Button(this); styleDialogButton(actionBtn);
        final TextView lblStart = new TextView(this); lblStart.setText("Start (date & time)"); lblStart.setTextColor(0xFF445A5D); lblStart.setPadding(0,p,0,4);
        final Button startDateBtn = new Button(this); styleDialogButton(startDateBtn);
        final Button startTimeBtn = new Button(this); styleDialogButton(startTimeBtn);
        final TextView lblEnd = new TextView(this); lblEnd.setText("End (date & time)"); lblEnd.setTextColor(0xFF445A5D); lblEnd.setPadding(0,p,0,4);
        final Button endDateBtn = new Button(this); styleDialogButton(endDateBtn);
        final Button endTimeBtn = new Button(this); styleDialogButton(endTimeBtn);
        final TextView summary = new TextView(this); summary.setTextColor(0xFF1A6D60); summary.setTextSize(12f); summary.setPadding(0,p,0,0);
        final EditText reason = new EditText(this); reason.setHint("Reason (optional)"); reason.setTextColor(0xFF152225); reason.setHintTextColor(0xFF7A8A8D); reason.setBackgroundColor(0xFFFFFFFF); reason.setPadding(p,p,p,p);

        Runnable refreshLabels = () -> {
            java.text.SimpleDateFormat df = new java.text.SimpleDateFormat("EEE, dd MMM yyyy", Locale.US);
            java.text.SimpleDateFormat tf = new java.text.SimpleDateFormat("HH:mm", Locale.US);
            actionBtn.setText("Rule: " + actions[actionIdx[0]]);
            startDateBtn.setText("Start date: " + df.format(startCal.getTime()));
            startTimeBtn.setText("Start time: " + tf.format(startCal.getTime()));
            endDateBtn.setText("End date: " + df.format(endCal.getTime()));
            endTimeBtn.setText("End time: " + tf.format(endCal.getTime()));
            boolean needsEnd = actionIdx[0] == 0 || actionIdx[0] == 1;
            lblEnd.setVisibility(needsEnd ? View.VISIBLE : View.GONE);
            endDateBtn.setVisibility(needsEnd ? View.VISIBLE : View.GONE);
            endTimeBtn.setVisibility(needsEnd ? View.VISIBLE : View.GONE);
            if (actionIdx[0] == 0) summary.setText("This will BLOCK at start time and AUTO-UNBLOCK at end time.");
            else if (actionIdx[0] == 1) summary.setText("This will ALLOW/UNBLOCK at start time and AUTO-BLOCK at end time (connected until end).");
            else if (actionIdx[0] == 2) summary.setText("This will BLOCK once at the start time.");
            else summary.setText("This will UNBLOCK once at the start time.");
        };
        refreshLabels.run();

        actionBtn.setOnClickListener(v -> {
            String[] labels = new String[]{
                "Block until end time (auto-unblock at end)",
                "Allow until end time (then auto-block at end)",
                "Block at start time (one-time)",
                "Unblock at start time (one-time)"
            };
            new AlertDialog.Builder(this).setTitle("Select rule").setItems(labels, (dd,w) -> { actionIdx[0]=w; refreshLabels.run(); }).show();
        });
        startDateBtn.setOnClickListener(v -> new android.app.DatePickerDialog(this, (view,y,m,day) -> { startCal.set(java.util.Calendar.YEAR,y); startCal.set(java.util.Calendar.MONTH,m); startCal.set(java.util.Calendar.DAY_OF_MONTH,day); refreshLabels.run(); }, startCal.get(java.util.Calendar.YEAR), startCal.get(java.util.Calendar.MONTH), startCal.get(java.util.Calendar.DAY_OF_MONTH)).show());
        startTimeBtn.setOnClickListener(v -> new android.app.TimePickerDialog(this, (view,h,min) -> { startCal.set(java.util.Calendar.HOUR_OF_DAY,h); startCal.set(java.util.Calendar.MINUTE,min); startCal.set(java.util.Calendar.SECOND,0); refreshLabels.run(); }, startCal.get(java.util.Calendar.HOUR_OF_DAY), startCal.get(java.util.Calendar.MINUTE), true).show());
        endDateBtn.setOnClickListener(v -> new android.app.DatePickerDialog(this, (view,y,m,day) -> { endCal.set(java.util.Calendar.YEAR,y); endCal.set(java.util.Calendar.MONTH,m); endCal.set(java.util.Calendar.DAY_OF_MONTH,day); refreshLabels.run(); }, endCal.get(java.util.Calendar.YEAR), endCal.get(java.util.Calendar.MONTH), endCal.get(java.util.Calendar.DAY_OF_MONTH)).show());
        endTimeBtn.setOnClickListener(v -> new android.app.TimePickerDialog(this, (view,h,min) -> { endCal.set(java.util.Calendar.HOUR_OF_DAY,h); endCal.set(java.util.Calendar.MINUTE,min); endCal.set(java.util.Calendar.SECOND,0); refreshLabels.run(); }, endCal.get(java.util.Calendar.HOUR_OF_DAY), endCal.get(java.util.Calendar.MINUTE), true).show());

        box.addView(actionBtn); box.addView(summary); box.addView(lblStart); box.addView(startDateBtn); box.addView(startTimeBtn); box.addView(lblEnd); box.addView(endDateBtn); box.addView(endTimeBtn);
        TextView lblReason = new TextView(this); lblReason.setText("Reason (optional)"); lblReason.setTextColor(0xFF445A5D); lblReason.setPadding(0,p,0,4); box.addView(lblReason); box.addView(reason);
        sv.addView(box);

        new AlertDialog.Builder(this).setTitle("Add timer / schedule").setView(sv)
            .setPositiveButton("Save schedule", (d,w) -> {
                final String why = reason.getText().toString().trim();
                final int mode = actionIdx[0];
                final long startMs = startCal.getTimeInMillis();
                final long endMs = endCal.getTimeInMillis();
                new Thread(() -> {
                    try {
                        java.text.SimpleDateFormat sql = new java.text.SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US); sql.setTimeZone(TimeZone.getTimeZone("UTC"));
                        String startUtc = sql.format(new Date(startMs));
                        String endUtc = sql.format(new Date(endMs));
                        long now = System.currentTimeMillis();
                        boolean needsEnd = (mode == 0 || mode == 1);
                        if (needsEnd && endMs <= startMs) throw new Exception("End time must be after start time.");

                        String startAction = (mode == 0 || mode == 2) ? "block" : "unblock";
                        String endAction = (mode == 0) ? "unblock" : "block";

                        // start
                        if (startMs <= now + 60000) {
                            for (String id : ids) {
                                Map<String,String> row = db.getDevice(id); if (row==null) row=device;
                                String mac = val(row,"mac", val(device,"mac",""));
                                router.reload();
                                try { router.setBlocked(mac, "block".equals(startAction), why.isEmpty()?"schedule":why); } catch (Exception e) { if (!isLocalMode()) throw e; }
                                ContentValues cv = deviceCv(row); cv.put("blocked", "block".equals(startAction)?1:0); cv.put("blocked_reason", "block".equals(startAction)?(why.isEmpty()?"schedule":why):""); cv.put("blocked_at", "block".equals(startAction)?RouterClient.nowSql():""); db.upsertDevice(cv);
                            }
                        } else {
                            for (String id : ids) {
                                ContentValues t = new ContentValues(); t.put("id", UUID.randomUUID().toString()); t.put("device_id", id);
                                t.put("action", startAction); t.put("run_at", startUtc); t.put("status","pending");
                                t.put("reason", why.isEmpty()?"scheduled start":why); t.put("created_at", RouterClient.nowSql()); db.insertTimer(t);
                            }
                        }
                        // end
                        if (needsEnd) {
                            for (String id : ids) {
                                ContentValues t = new ContentValues(); t.put("id", UUID.randomUUID().toString()); t.put("device_id", id);
                                t.put("action", endAction); t.put("run_at", endUtc); t.put("status","pending");
                                t.put("reason", "Scheduled end (" + endAction + ")" + (why.isEmpty()?"":" - "+why)); t.put("created_at", RouterClient.nowSql()); db.insertTimer(t);
                            }
                        }
                        db.log("info","timer_created","Schedule saved: " + actions[mode], val(device,"id",""), null);
                        runOnUiThread(() -> { toast("Schedule saved"); loadDevicesFromDb(); renderDevices(); loadTimers(); if("timers".equals(currentTab)) renderTimers(); updateWidget(); });
                    } catch (final Exception e) {
                        runOnUiThread(() -> toast("Error: " + e.getMessage()));
                    }
                }).start();
            })
            .setNegativeButton("Cancel", null).show();
    }

    private void styleDialogButton(Button b) {
        b.setAllCaps(false);
        b.setTextColor(0xFF145247);
        b.setBackgroundTintList(android.content.res.ColorStateList.valueOf(0xFFDCEFEB));
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT);
        lp.topMargin = (int)(8*getResources().getDisplayMetrics().density);
        b.setLayoutParams(lp);
    }

    private void showTimerDialog(final Map<String,String> device, final List<String> ids) {
        final EditText minutes = new EditText(this);
        minutes.setInputType(InputType.TYPE_CLASS_NUMBER);
        minutes.setHint("Minutes (e.g. 30)");
        minutes.setTextColor(0xFF152225); minutes.setHintTextColor(0xFF7A8A8D);
        final EditText reason = new EditText(this); reason.setHint("Reason (optional)");
        reason.setTextColor(0xFF152225); reason.setHintTextColor(0xFF7A8A8D);
        LinearLayout box = new LinearLayout(this); box.setOrientation(LinearLayout.VERTICAL); int p=(int)(16*getResources().getDisplayMetrics().density);
        box.setPadding(p,p,p,0); box.addView(minutes); box.addView(reason);
        new AlertDialog.Builder(this).setTitle("Block timer for " + val(device,"name","device"))
            .setView(box)
            .setPositiveButton("Start timer", (d,w) -> {
                String m = minutes.getText().toString().trim();
                int mins = 0; try { mins = Integer.parseInt(m); } catch(Exception ignored){}
                if (mins <= 0) { toast("Enter valid minutes"); return; }
                final int fmins = mins;
                final String why = reason.getText().toString().trim();
                new Thread(() -> {
                    try {
                        for (String id : ids) {
                            Map<String,String> row = db.getDevice(id); if (row==null) row=device;
                            String mac = val(row,"mac", val(device,"mac",""));
                            router.reload();
                            try { router.setBlocked(mac, true, why.isEmpty()?"timer":why); } catch (Exception e) { if (!isLocalMode()) throw e; }
                            ContentValues cv = deviceCv(row); cv.put("blocked",1); cv.put("blocked_reason", why.isEmpty()?"timer":why); cv.put("blocked_at", RouterClient.nowSql()); db.upsertDevice(cv);
                        }
                        long runAt = System.currentTimeMillis() + (fmins * 60L * 1000L);
                        for (String id : ids) {
                            ContentValues t = new ContentValues();
                            t.put("id", UUID.randomUUID().toString());
                            t.put("device_id", id);
                            t.put("action", "unblock");
                            t.put("run_at", new java.text.SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US){{setTimeZone(TimeZone.getTimeZone("UTC"));}}.format(new Date(runAt)));
                            t.put("status", "pending");
                            t.put("reason", "Auto-unblock after " + fmins + " min" + (why.isEmpty()?"":" ("+why+")"));
                            t.put("created_at", RouterClient.nowSql());
                            db.insertTimer(t);
                        }
                        db.log("info","timer_created","Timer set for "+fmins+" min", val(device,"id",""), null);
                        runOnUiThread(() -> { toast("Blocked. Will auto-unblock in " + fmins + " min"); loadDevicesFromDb(); renderDevices(); loadTimers(); if("timers".equals(currentTab)) renderTimers(); updateWidget(); });
                    } catch (final Exception e) {
                        runOnUiThread(() -> toast("Error: " + e.getMessage()));
                    }
                }).start();
            }).setNegativeButton("Cancel", null).show();
    }

    private void showRenameDialog(final Map<String,String> device) {
        final EditText inp = new EditText(this); inp.setText(val(device,"name","")); inp.setTextColor(0xFF152225); inp.setHintTextColor(0xFF7A8A8D);
        new AlertDialog.Builder(this).setTitle("Rename device").setView(inp)
            .setPositiveButton("Save", (d,w) -> {
                String name = inp.getText().toString().trim(); if(name.isEmpty()) return;
                ContentValues cv = deviceCv(device); cv.put("name", name); db.upsertDevice(cv);
                loadDevicesFromDb(); renderDevices(); toast("Renamed");
            }).setNegativeButton("Cancel", null).show();
    }

    private void confirmDelete(final Map<String,String> device, final List<String> ids) {
        new AlertDialog.Builder(this).setTitle("Delete device").setMessage("Remove this device from the list?")
            .setPositiveButton("Delete", (d,w) -> {
                for (String id: ids) db.deleteDevice(id);
                db.deleteDevice(val(device,"id",""));
                loadDevicesFromDb(); renderDevices(); updateWidget(); toast("Deleted");
            }).setNegativeButton("Cancel", null).show();
    }

    private void showTimerActions(final Map<String,String> timer) {
        new AlertDialog.Builder(this).setTitle("Timer")
                .setMessage(val(timer,"action","") + " " + val(timer,"device_name", val(timer,"device_id","")) + "\n" + val(timer,"run_at","") + "\n" + val(timer,"status",""))
                .setPositiveButton("Delete", (d,w) -> { db.deleteTimer(val(timer,"id","")); loadTimers(); renderTimers(); updateWidget(); })
                .setNegativeButton("Close", null).show();
    }

    private void runDueTimers() {
        new Thread(() -> {
            try {
                List<Map<String,String>> due = db.pendingDueTimers(RouterClient.nowSql());
                for (Map<String,String> t : due) {
                    String action = val(t,"action",""); String deviceId = val(t,"device_id",""); String timerId = val(t,"id","");
                    Map<String,String> device = db.getDevice(deviceId);
                    try {
                        if (device != null) {
                            String mac = val(device,"mac","");
                            boolean block = "block".equals(action);
                            router.reload();
                            try { router.setBlocked(mac, block, "timer"); } catch (Exception e) { if (!isLocalMode()) throw e; }
                            ContentValues cv = deviceCv(device); cv.put("blocked", block?1:0); cv.put("blocked_reason", block?"timer":""); cv.put("blocked_at", block?RouterClient.nowSql():""); db.upsertDevice(cv);
                        }
                        db.updateTimerStatus(timerId, "done", "", RouterClient.nowSql());
                        db.log("info","timer_executed","Timer executed: "+action, deviceId, timerId);
                        final String dn = device!=null?val(device,"name",deviceId):deviceId;
                        runOnUiThread(() -> { toast("Timer executed: " + action + " " + dn); loadDevicesFromDb(); if("devices".equals(currentTab)) renderDevices(); loadTimers(); if("timers".equals(currentTab)) renderTimers(); updateWidget(); });
                    } catch (Exception e) {
                        db.updateTimerStatus(timerId, "failed", e.getMessage(), RouterClient.nowSql());
                    }
                }
            } catch (Exception ignored) {}
        }).start();
    }

    private void updateWidget() {
        try {
            List<Map<String,String>> all = db.listDevices();
            int total=0, online=0, blocked=0;
            for (Map<String,String> d : all) { if (isRouterDevice(d)) continue; total++; if("1".equals(d.get("online"))) online++; if("1".equals(d.get("blocked"))) blocked++; }
            int allowed = Math.max(0, total - blocked);
            SharedPreferences prefs = getSharedPreferences(RouterWidgetProvider.PREFS, Context.MODE_PRIVATE);
            prefs.edit().putString("total", String.valueOf(total)).putString("online", String.valueOf(online))
                    .putString("blocked", String.valueOf(blocked)).putString("allowed", String.valueOf(allowed))
                    .putString("updated", "Updated " + DateFormat.getTimeInstance(DateFormat.SHORT).format(new Date())).apply();
            RouterWidgetProvider.updateAll(this);
        } catch (Exception ignored) {}
    }

    private void notifyNewDevices(List<Map<String,String>> newOnes) {
        String names = "";
        int n = Math.min(3, newOnes.size());
        for (int i=0;i<n;i++){ if(i>0) names+=", "; names+=val(newOnes.get(i),"name", val(newOnes.get(i),"ip","device")); }
        if (newOnes.size()>3) names += " +" + (newOnes.size()-3) + " more";
        final String msg = "New device connected: " + names;
        toast(msg);
        try {
            NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
            if (nm == null) return;
            android.content.Intent openIntent = new android.content.Intent(this, MainActivity.class);
            openIntent.setFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK | android.content.Intent.FLAG_ACTIVITY_CLEAR_TOP);
            int flags = android.app.PendingIntent.FLAG_UPDATE_CURRENT;
            if (Build.VERSION.SDK_INT >= 23) flags |= android.app.PendingIntent.FLAG_IMMUTABLE;
            android.app.PendingIntent pi = android.app.PendingIntent.getActivity(this, 1001, openIntent, flags);

            android.app.Notification.Builder b;
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) b = new android.app.Notification.Builder(this, CHANNEL_ID);
            else b = new android.app.Notification.Builder(this);
            b.setContentTitle("Router Control");
            b.setContentText(msg);
            b.setSmallIcon(android.R.drawable.stat_notify_more);
            b.setAutoCancel(true);
            b.setContentIntent(pi);
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.JELLY_BEAN) b.setStyle(new android.app.Notification.BigTextStyle().bigText(msg));
            nm.notify((int)(System.currentTimeMillis()%Integer.MAX_VALUE), b.build());
        } catch (Exception ignored) {}
    }

    private void createNotificationChannel() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            NotificationChannel channel = new NotificationChannel(CHANNEL_ID, "Router Control Alerts", NotificationManager.IMPORTANCE_DEFAULT);
            channel.setDescription("Alerts when new devices connect or router events happen");
            NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
            if (nm != null) nm.createNotificationChannel(channel);
        }
    }
    private void requestNotificationPermission() {
        if (Build.VERSION.SDK_INT >= 33) {
            if (checkSelfPermission(android.Manifest.permission.POST_NOTIFICATIONS) != android.content.pm.PackageManager.PERMISSION_GRANTED) {
                requestPermissions(new String[]{android.Manifest.permission.POST_NOTIFICATIONS}, 1001);
            }
        }
    }

    private ContentValues deviceCv(Map<String,String> d) {
        ContentValues cv = new ContentValues();
        cv.put("id", val(d,"id","")); cv.put("name", val(d,"name","")); cv.put("hostname", val(d,"hostname",""));
        cv.put("mac", val(d,"mac","")); cv.put("ip", val(d,"ip","")); cv.put("type", val(d,"type","device"));
        cv.put("online", "1".equals(val(d,"online","0"))?1:0); cv.put("blocked", "1".equals(val(d,"blocked","0"))?1:0);
        cv.put("blocked_reason", val(d,"blocked_reason","")); cv.put("blocked_at", val(d,"blocked_at",""));
        cv.put("first_seen", val(d,"first_seen", RouterClient.nowSql())); cv.put("last_seen", val(d,"last_seen", RouterClient.nowSql()));
        cv.put("raw_json", val(d,"raw_json",""));
        return cv;
    }

    private String getMacsForDevice(Map<String,String> d) {
        try { String raw = val(d,"raw_json",""); if(!raw.isEmpty()){ org.json.JSONObject o=new org.json.JSONObject(raw); String m=o.optString("macs",""); if(!m.isEmpty()) return m; } } catch(Exception ignored){}
        return val(d,"mac","");
    }
    private String getIdsForDevice(Map<String,String> d) {
        try { String raw = val(d,"raw_json",""); if(!raw.isEmpty()){ org.json.JSONObject o=new org.json.JSONObject(raw); String m=o.optString("ids",""); if(!m.isEmpty()) return m; } } catch(Exception ignored){}
        return val(d,"id","");
    }
    private List<String> parseCsv(String s){ List<String> out=new ArrayList<String>(); if(s==null) return out; for(String p: s.split(",")){ String t=p.trim(); if(!t.isEmpty()) out.add(t);} return out; }
    private boolean containsToken(String csv, String v){ for(String p: parseCsv(csv)){ if(p.equalsIgnoreCase(v)) return true; } return false; }
    private static boolean isIp(String s){ return s!=null && s.matches("\\d+\\.\\d+\\.\\d+\\.\\d+"); }
    private boolean isLocalMode(){ String m=db.getSetting("mode","tozed"); return "local".equals(m)||"demo".equals(m); }
    private static String val(Map<String,String> m, String k, String d){ if(m==null) return d; String v=m.get(k); return (v==null||v.isEmpty())?d:v; }
    private void toast(String m){ Toast.makeText(this, m, Toast.LENGTH_SHORT).show(); }
}
