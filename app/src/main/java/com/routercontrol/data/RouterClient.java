package com.routercontrol.data;

import android.content.ContentValues;
import android.content.Context;
import android.net.ConnectivityManager;
import android.net.NetworkInfo;
import android.os.Build;
import android.text.TextUtils;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.Inet4Address;
import java.net.InetAddress;
import java.net.NetworkInterface;
import java.net.URL;
import java.security.MessageDigest;
import java.text.SimpleDateFormat;
import java.util.ArrayList;
import java.util.Collections;
import java.util.Date;
import java.util.HashMap;
import java.util.Iterator;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.TimeZone;
import java.util.UUID;

public class RouterClient {
    private final Context ctx;
    private final AppDb db;
    private String baseUrl;
    private String username;
    private String password;
    private String sessionId;
    private String token = "";
    private String cookie = "";

    public RouterClient(Context ctx, AppDb db) {
        this.ctx = ctx.getApplicationContext();
        this.db = db;
        Map<String,String> s = db.getAllSettings();
        this.baseUrl = trimSlash(s.get("routerUrl") != null ? s.get("routerUrl") : "http://192.168.1.1");
        this.username = s.get("username") != null ? s.get("username") : "admin";
        this.password = s.get("password") != null ? s.get("password") : "";
        this.sessionId = UUID.randomUUID().toString().replace("-","") + UUID.randomUUID().toString().replace("-","");
    }

    public void reload() {
        Map<String,String> s = db.getAllSettings();
        this.baseUrl = trimSlash(val(s,"routerUrl","http://192.168.1.1"));
        this.username = val(s,"username","admin");
        this.password = val(s,"password","");
    }

    private static String val(Map<String,String> m, String k, String d){ String v=m.get(k); return (v==null||v.trim().isEmpty())?d:v; }
    private static String trimSlash(String u){ if(u==null) return ""; u=u.trim(); while(u.endsWith("/")) u=u.substring(0,u.length()-1); return u; }

    public static String nowIso() {
        SimpleDateFormat f = new SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss'Z'", Locale.US);
        f.setTimeZone(TimeZone.getTimeZone("UTC"));
        return f.format(new Date());
    }
    public static String nowSql() {
        SimpleDateFormat f = new SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US);
        f.setTimeZone(TimeZone.getTimeZone("UTC"));
        return f.format(new Date());
    }

    public static String normMac(String mac) {
        if (mac == null) return "";
        mac = mac.trim().toLowerCase().replace("-", ":");
        String[] parts = mac.split(":");
        if (parts.length != 6) return mac.equals("") ? "" : mac;
        StringBuilder sb = new StringBuilder();
        for (int i=0;i<6;i++){
            String p = parts[i];
            if (p.length()==1) p = "0"+p;
            if (i>0) sb.append(":");
            sb.append(p);
        }
        return sb.toString();
    }

    private JSONObject post(String urlStr, JSONObject payload) throws Exception {
        URL url = new URL(urlStr);
        HttpURLConnection c = (HttpURLConnection) url.openConnection();
        c.setRequestMethod("POST");
        c.setConnectTimeout(5000);
        c.setReadTimeout(12000);
        c.setDoOutput(true);
        c.setRequestProperty("Content-Type", "application/json;charset=UTF-8");
        c.setRequestProperty("Accept", "application/json, text/plain, */*");
        c.setRequestProperty("X-Requested-With", "XMLHttpRequest");
        c.setRequestProperty("Origin", baseUrl);
        c.setRequestProperty("Referer", baseUrl + "/");
        if (!cookie.isEmpty()) c.setRequestProperty("Cookie", cookie);
        byte[] bytes = payload.toString().getBytes("UTF-8");
        OutputStream os = c.getOutputStream();
        os.write(bytes); os.flush(); os.close();
        int code = c.getResponseCode();
        BufferedReader br = new BufferedReader(new InputStreamReader((code>=200 && code<400)?c.getInputStream():c.getErrorStream(), "UTF-8"));
        StringBuilder sb = new StringBuilder(); String line; while((line=br.readLine())!=null){ sb.append(line); }
        br.close();
        String sc = c.getHeaderField("Set-Cookie");
        if (sc != null && !sc.isEmpty()) {
            // keep simple cookie
            String first = sc.split(";",2)[0];
            if (!first.isEmpty()) cookie = first;
        }
        c.disconnect();
        String body = sb.toString().trim();
        if (body.isEmpty()) return new JSONObject();
        return new JSONObject(body);
    }

    private JSONObject req(Object cmd, String method, JSONObject extra) throws Exception {
        JSONObject p = extra != null ? new JSONObject(extra.toString()) : new JSONObject();
        p.put("cmd", cmd);
        p.put("method", method);
        p.put("sessionId", sessionId);
        p.put("token", token);
        return post(baseUrl + "/cgi-bin/http.cgi", p);
    }

    private void refreshToken() {
        try {
            JSONObject r = req("f3b70f2f-8721-48c4-87ec-22d8c92dd3c9", "GET", null);
            if (r.has("token")) token = r.optString("token", token);
        } catch (Exception ignored) {}
    }

    public void login() throws Exception {
        if (username.isEmpty() || password.isEmpty()) throw new Exception("Router username and password are required.");
        try { req("835e31b3-a45a-4504-80df-586bf8a509aa", "GET", null); } catch (Exception ignored) {}
        JSONObject tok = req("3830c61a-620d-47da-ae47-33d8401401c4", "GET", null);
        token = tok.optString("token", "");
        if (token.isEmpty()) throw new Exception("Could not get router login token.");
        JSONObject extra = new JSONObject();
        extra.put("username", username);
        extra.put("passwd", sha256(token + password));
        extra.put("token", token);
        extra.put("sessionId", "");
        JSONObject resp = req("d2aa9843-494b-4947-9621-a46ec652ecd9", "POST", extra);
        boolean ok = resp.optBoolean("success", false) && !"fail".equals(resp.optString("login_fail","")) && !"fail".equals(resp.optString("login_fail2",""));
        if (!ok) {
            String msg = "Router login failed.";
            if ("fail".equals(resp.optString("login_fail",""))) msg = "Router login failed: wrong username or password.";
            throw new Exception(msg);
        }
        if (resp.has("sessionId")) sessionId = resp.optString("sessionId", sessionId);
        if (resp.has("token")) token = resp.optString("token", token);
    }

    private static String sha256(String s) throws Exception {
        MessageDigest md = MessageDigest.getInstance("SHA-256");
        byte[] b = md.digest(s.getBytes("UTF-8"));
        StringBuilder sb = new StringBuilder();
        for (byte x : b) sb.append(String.format("%02x", x));
        return sb.toString();
    }

    public List<Map<String,String>> fetchDevices() throws Exception {
        String mode = val(db.getAllSettings(), "mode", "tozed");
        if ("demo".equals(mode)) return demoDevices();
        if ("local".equals(mode)) return scanLocalDevices();
        // tozed
        login();
        JSONObject resp = req("5332f5ee-5be9-4843-b85f-1b251aa5f4ff", "GET", null);
        JSONArray dhcp = resp.optJSONArray("dhcp_list_info");
        if (dhcp == null) dhcp = new JSONArray();
        List<Map<String,String>> filterList = getMacFilterListSafe();
        Map<String,Boolean> blockedMacs = new HashMap<>();
        for (Map<String,String> rule : filterList) {
            String mac = normMac(rule.get("mac"));
            if (!mac.isEmpty() && "1".equals(rule.get("enableRule"))) blockedMacs.put(mac, true);
        }

        Map<String,JSONObject> w24 = mapByIp(resp.optJSONArray("wlan24g_wifi_info"));
        Map<String,JSONObject> w5 = mapByIp(resp.optJSONArray("wlan5g_wifi_info"));
        Map<String,JSONObject> w6 = mapByIp(resp.optJSONArray("wlan6g_wifi_info"));

        List<Map<String,String>> out = new ArrayList<>();
        for (int i=0;i<dhcp.length();i++) {
            JSONObject row = dhcp.optJSONObject(i); if (row==null) continue;
            String mac = normMac(row.optString("mac",""));
            String ip = row.optString("ip","").trim();
            if (ip.isEmpty() && mac.isEmpty()) continue;
            String hostname = row.optString("hostname","").trim();
            if ("*".equals(hostname)) hostname = "";
            String iface = row.optString("interface","").trim().toLowerCase();
            String type = ("wlan".equals(iface) || "wifi".equals(iface)) ? guessType(hostname) : "desktop";
            String id = !mac.isEmpty() ? mac : ip;
            String name = !hostname.isEmpty() ? hostname : (!ip.isEmpty()?ip:id);
            Map<String,String> d = new HashMap<>();
            d.put("id", id);
            d.put("name", name);
            d.put("hostname", hostname);
            d.put("mac", mac);
            d.put("ip", ip);
            d.put("type", type);
            d.put("online", "1");
            d.put("blocked", (!mac.isEmpty() && blockedMacs.containsKey(mac)) ? "1":"0");
            out.add(d);
        }
        // include blocked-only
        for (Map<String,String> rule : filterList) {
            String mac = normMac(rule.get("mac"));
            if (mac.isEmpty() || !"1".equals(rule.get("enableRule"))) continue;
            boolean exists=false; for(Map<String,String> d:out){ if(mac.equals(d.get("mac"))){exists=true;break;} }
            if (exists) continue;
            Map<String,String> d=new HashMap<>(); d.put("id",mac); d.put("name", !rule.get("remark").isEmpty()?rule.get("remark"):mac); d.put("hostname",""); d.put("mac",mac); d.put("ip",""); d.put("type","device"); d.put("online","0"); d.put("blocked","1"); out.add(d);
        }
        return out;
    }

    private Map<String,JSONObject> mapByIp(JSONArray arr){
        Map<String,JSONObject> m=new HashMap<>(); if(arr==null) return m;
        for(int i=0;i<arr.length();i++){ JSONObject o=arr.optJSONObject(i); if(o==null) continue; String ip=o.optString("ip","").trim(); if(!ip.isEmpty()) m.put(ip,o);} return m;
    }

    private List<Map<String,String>> getMacFilterListSafe(){
        try { return getMacFilterList(); } catch(Exception e){ return new ArrayList<>(); }
    }

    private List<Map<String,String>> getMacFilterList() throws Exception {
        JSONObject extra = new JSONObject(); extra.put("getfun", true);
        JSONObject resp = req(23, "GET", extra);
        JSONArray arr = resp.optJSONArray("datas");
        List<Map<String,String>> out = new ArrayList<>();
        if (arr == null) return out;
        for (int i=0;i<arr.length();i++) {
            JSONObject o = arr.optJSONObject(i); if (o==null) continue;
            Map<String,String> m = new HashMap<>();
            m.put("id", String.valueOf(o.opt("id")));
            m.put("mac", o.optString("mac",""));
            m.put("remark", o.optString("remark",""));
            Object en = o.opt("enableRule");
            boolean enb = false;
            if (en instanceof Boolean) enb = ((Boolean)en).booleanValue();
            else if (en != null) { String es = String.valueOf(en); enb = "1".equals(es) || "true".equalsIgnoreCase(es); }
            m.put("enableRule", enb ? "1" : "0");
            out.add(m);
        }
        return out;
    }

    private void saveMacFilterList(List<Map<String,String>> list) throws Exception {
        refreshToken();
        JSONArray arr = new JSONArray();
        for (Map<String,String> r : list) {
            JSONObject o = new JSONObject();
            if (r.get("id") != null && !r.get("id").isEmpty() && !"null".equals(r.get("id"))) {
                try { o.put("id", Integer.parseInt(r.get("id"))); } catch(Exception e){ o.put("id", r.get("id")); }
            }
            o.put("mac", r.get("mac"));
            o.put("remark", r.get("remark") == null ? "" : r.get("remark"));
            o.put("enableRule", "1".equals(r.get("enableRule")));
            arr.put(o);
        }
        JSONObject extra = new JSONObject();
        extra.put("success", true);
        extra.put("datas", arr);
        JSONObject resp = req(23, "POST", extra);
        if (!resp.optBoolean("success", false)) throw new Exception("Router rejected MAC filter update.");
    }

    public void setBlocked(String mac, boolean block, String reason) throws Exception {
        String mode = val(db.getAllSettings(), "mode", "tozed");
        if ("demo".equals(mode) || "local".equals(mode)) return; // local/demo: local-only state
        login();
        mac = normMac(mac);
        if (mac.isEmpty()) throw new Exception("Device has no MAC address; cannot block on router.");
        List<Map<String,String>> list = getMacFilterList();
        List<Map<String,String>> out = new ArrayList<>();
        boolean found = false;
        for (Map<String,String> rule : list) {
            String rm = normMac(rule.get("mac"));
            if (rm.equals(mac)) {
                found = true;
                if (block) { rule.put("enableRule","1"); if (reason!=null && !reason.isEmpty()) rule.put("remark", reason); out.add(rule); }
                // if unblock: drop rule
            } else {
                out.add(rule);
            }
        }
        if (block && !found) {
            Map<String,String> nr = new HashMap<>();
            nr.put("mac", mac);
            nr.put("remark", reason == null ? "blocked-by-router-control" : reason);
            nr.put("enableRule", "1");
            out.add(nr);
        }
        saveMacFilterList(out);
    }

    private List<Map<String,String>> demoDevices() {
        List<Map<String,String>> out = new ArrayList<>();
        out.add(makeDemo("dev_phone_amy","Amy's Phone","AA:BB:CC:11:22:33","192.168.1.101","phone",true,false));
        out.add(makeDemo("dev_laptop_jake","Jake's Laptop","AA:BB:CC:44:55:66","192.168.1.102","laptop",true,false));
        out.add(makeDemo("dev_tv_living","Living Room TV","AA:BB:CC:77:88:99","192.168.1.103","tv",false,false));
        out.add(makeDemo("dev_console","Game Console","AA:BB:CC:AA:BB:01","192.168.1.104","console",true,false));
        out.add(makeDemo("dev_tablet","Kids Tablet","AA:BB:CC:AA:BB:02","192.168.1.105","tablet",true,false));
        out.add(makeDemo("dev_guest","Guest Device","AA:BB:CC:DD:EE:FF","192.168.1.150","phone",false,false));
        return out;
    }
    private Map<String,String> makeDemo(String id,String name,String mac,String ip,String type,boolean online,boolean blocked){
        Map<String,String> d=new HashMap<>(); d.put("id",id); d.put("name",name); d.put("hostname",""); d.put("mac",normMac(mac)); d.put("ip",ip); d.put("type",type); d.put("online",online?"1":"0"); d.put("blocked",blocked?"1":"0"); return d;
    }

    private List<Map<String,String>> scanLocalDevices() {
        List<Map<String,String>> out = new ArrayList<>();
        // read ARP table
        try {
            Process p = Runtime.getRuntime().exec(new String[]{"sh","-c","ip neigh show"});
            BufferedReader br = new BufferedReader(new InputStreamReader(p.getInputStream()));
            String line;
            while((line=br.readLine())!=null){
                // 192.168.1.1 dev wlan0 lladdr xx:xx:xx:xx:xx:xx REACHABLE
                String[] parts = line.trim().split("\\s+");
                if (parts.length < 4) continue;
                String ip = parts[0]; String mac=""; String state="";
                for(int i=0;i<parts.length-1;i++){ if("lladdr".equals(parts[i])) mac = parts[i+1]; }
                state = parts[parts.length-1];
                if (mac.isEmpty() || "00:00:00:00:00:00".equals(mac)) continue;
                mac = normMac(mac);
                Map<String,String> d=new HashMap<>();
                d.put("id", mac); d.put("name", ip); d.put("hostname",""); d.put("mac",mac); d.put("ip",ip);
                d.put("type","device"); d.put("online", "REACHABLE".equalsIgnoreCase(state)||"STALE".equalsIgnoreCase(state)||"DELAY".equalsIgnoreCase(state)?"1":"0");
                d.put("blocked","0");
                out.add(d);
            }
            br.close();
        } catch (Exception ignored) {}
        // add this device
        try {
            String myIp = getLocalIp();
            String myMac = getLocalMac();
            if (myIp != null) {
                Map<String,String> d=new HashMap<>(); d.put("id", myMac!=null?myMac:myIp); d.put("name","This phone"); d.put("hostname", Build.MODEL); d.put("mac",myMac!=null?myMac:""); d.put("ip",myIp); d.put("type","phone"); d.put("online","1"); d.put("blocked","0"); d.put("isThis","1"); out.add(d);
            }
        } catch (Exception ignored) {}
        return out;
    }

    public static String getLocalIp() {
        try {
            for (NetworkInterface ni : Collections.list(NetworkInterface.getNetworkInterfaces())) {
                if (!ni.isUp() || ni.isLoopback()) continue;
                for (InetAddress a : Collections.list(ni.getInetAddresses())) {
                    if (!a.isLoopbackAddress() && a instanceof Inet4Address) return a.getHostAddress();
                }
            }
        } catch (Exception ignored) {}
        return null;
    }
    public static String getLocalMac() {
        try {
            for (NetworkInterface ni : Collections.list(NetworkInterface.getNetworkInterfaces())) {
                if (!ni.isUp() || ni.isLoopback()) continue;
                byte[] mac = ni.getHardwareAddress(); if (mac==null) continue;
                StringBuilder sb=new StringBuilder(); for(int i=0;i<mac.length;i++){ if(i>0) sb.append(":"); sb.append(String.format("%02x", mac[i])); }
                String m=sb.toString(); if(!m.equals("00:00:00:00:00:00")) return m;
            }
        } catch (Exception ignored) {}
        return null;
    }

    private static String guessType(String hostname){
        String h = hostname==null?"":hostname.toLowerCase();
        if (h.contains("iphone")||h.contains("android")||h.contains("phone")) return "phone";
        if (h.contains("tv")) return "tv";
        if (h.contains("laptop")||h.contains("desktop")||h.contains("pc")) return "laptop";
        return "device";
    }
}
