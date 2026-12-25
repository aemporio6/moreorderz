package com.moreorderz.capture;

import java.util.regex.Matcher;
import java.util.regex.Pattern;

/** What are these words? A number is only called by its name when its own check digit is right (postal, UPS, container); one that only looks like it says "check". */
final class Words {
    private static String find(String s, String re) { Matcher m = Pattern.compile("(?<![A-Z0-9])(" + re + ")(?![A-Z0-9])").matcher(s); return m.find() ? m.group(1) : null; }

    /** {what it is, its number or ""} */
    static String[] what(String text) {
        String u = text.toUpperCase(), t = u.replaceAll("(?<=[A-Z0-9])[ ](?=[A-Z0-9])", ""), n;      // "1Z 999 AA1 01 …" is printed with gaps
        for (String s : new String[] { u, t }) {
            Matcher m = Pattern.compile("[A-Z]{2}\\d{9}[A-Z]{2}").matcher(s); while (m.find()) if (post(m.group())) return new String[] { "Tracking number · " + (m.group().endsWith("GB") ? "Royal Mail" : m.group().endsWith("CN") ? "China Post" : "post"), m.group() };
            m = Pattern.compile("1Z[0-9A-Z]{16}").matcher(s); while (m.find()) if (ups(m.group())) return new String[] { "Tracking number · UPS", m.group() };
            m = Pattern.compile("[A-Z]{3}[UJZ]\\d{7}").matcher(s); while (m.find()) if (box(m.group())) return new String[] { "Container number", m.group() };
        }
        if ((n = find(u, "FBA[0-9A-Z]{8,12}")) != null) return new String[] { "Amazon FBA shipment", n }; if ((n = find(u, "\\d{3}-\\d{7}-\\d{7}")) != null) return new String[] { "Amazon order number", n }; if ((n = find(u, "\\d{2}-\\d{5}-\\d{5}")) != null) return new String[] { "eBay order number", n };
        if ((n = find(u, "YT\\d{16}")) != null) return new String[] { "Tracking number · YunExpress (check)", n }; if ((n = find(u, "H\\d{2}[A-Z]{3}\\d{10}")) != null) return new String[] { "Tracking number · Evri (check)", n };
        if (u.matches("(?s).*(TRACK|WAYBILL|AWB|单号|運單|运单).*") && (n = find(u, "[A-Z]{0,4}\\d{8,22}")) != null) return new String[] { "Tracking number (check)", n };
        if (text.trim().matches("(?i)https?://\\S+")) return new String[] { "Link", "" }; if (text.trim().matches("[A-Za-z]{0,4}\\d{10,22}")) return new String[] { "A number (check)", text.trim() };
        return new String[] { "Message", "" };
    }
    /** The place in MyTool.KINDS. */
    static int kind(String what) { return what.startsWith("Tracking") || what.startsWith("Container") || what.startsWith("Amazon FBA") ? 5 : what.equals("Message") ? 8 : 9; }

    /** Postal numbers (S10): eight digits weighed 8 6 4 2 3 5 9 7. */
    static boolean post(String s) { int[] w = { 8, 6, 4, 2, 3, 5, 9, 7 }; int k = 0; for (int i = 0; i < 8; i++) k += (s.charAt(2 + i) - '0') * w[i]; int c = 11 - k % 11; if (c == 10) c = 0; if (c == 11) c = 5; return c == s.charAt(10) - '0'; }
    static boolean ups(String s) { int k = 0; for (int i = 2; i < 17; i++) { char c = s.charAt(i); int v = c >= 'A' ? (c - 63) % 10 : c - '0'; k += i % 2 == 0 ? v : v * 2; } char l = s.charAt(17); return l >= '0' && l <= '9' && (10 - k % 10) % 10 == l - '0'; }
    static boolean box(String s) { int k = 0; for (int i = 0; i < 10; i++) { char c = s.charAt(i); int v; if (c <= '9') v = c - '0'; else { v = c - 'A' + 10; v += v > 32 ? 3 : v > 21 ? 2 : v > 10 ? 1 : 0; } k += v << i; } return k % 11 % 10 == s.charAt(10) - '0'; }
}
