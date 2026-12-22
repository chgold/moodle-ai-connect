<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Language strings for local_aiconnect (Hebrew).
 *
 * Strings that are not here fall back to English.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['admin_signatures_heading'] = 'AI Connect: חתימות אפליקציה שנדחו';
$string['admin_signatures_intro'] = 'בקשות שנשאו חתימת אפליקציה שהאתר לא יכול היה לקבל (מפתח שגוי, זמן שגוי, שימוש חוזר, בקשה ששונתה). בקשה כזו מטופלת כמו כל אפליקציה אחרת: המשתמש מאשר באתר. מה שמוצג כאן הוא מה שהאתר בדק; שום אסימון, סוד או חתימה לא נשמרים.';
$string['admin_signatures_none'] = 'אין חתימות שנדחו.';
$string['admin_signatures_parts'] = 'מה האתר בדק';
$string['admin_signatures_reason'] = 'סיבה';
$string['aiactions_applied'] = 'עוד {$a} בקשות ממתינות אושרו ובוצעו.';
$string['aiactions_apply_waiting'] = 'לאשר גם את שאר הבקשות הממתינות שהכלל הזה חל עליהן (הפעולה הזו: {$a->tool}, כל הפעולות שקשה לבטל: {$a->category})';
$string['aiactions_autonomy'] = 'מעכשיו לאפשר ל-{$a->client} להריץ את {$a->tool} בלי לשאול אותי';
$string['aiactions_cannot'] = 'כבר אי אפשר להחליט על הפעולה הזו (כבר הוחלט עליה או שתוקפה פג).';
$string['aiactions_client'] = 'לקוח AI';
$string['aiactions_confirm'] = 'לאשר ולהריץ';
$string['aiactions_created'] = 'התבקש';
$string['aiactions_done'] = 'אושר. הפעולה בוצעה פעם אחת.';
$string['aiactions_event'] = 'אירוע';
$string['aiactions_expires'] = 'תוקף עד';
$string['aiactions_failed'] = 'אושר, אבל הפעולה נכשלה. הפרטים למטה.';
$string['aiactions_grant_remove'] = 'להסיר';
$string['aiactions_grant_removed'] = 'ההרשאה הוסרה. בפעם הבאה הסוכן יבקש אישור שוב.';
$string['aiactions_grants'] = 'סוכנים שהרשית להם לפעול בלי לשאול';
$string['aiactions_heading'] = 'פעולות AI';
$string['aiactions_intro'] = 'סוכן AI שמחובר לחשבון שלך ביקש לבצע פעולה שמשנה או מוחקת נתונים. שום דבר לא קורה עד שתאשרו כאן.';
$string['aiactions_log'] = 'היסטוריה';
$string['aiactions_none'] = 'אין פעולות שמחכות לך.';
$string['aiactions_not_remembered'] = 'הפעולה בוצעה, אבל שום דבר לא נזכר ({$a}).';
$string['aiactions_notfound'] = 'הפעולה לא נמצאה, או שהיא שייכת למשתמש אחר.';
$string['aiactions_post_only'] = 'אפשר להחליט רק בכפתורים שבדף הזה.';
$string['aiactions_recent'] = 'החלטות אחרונות';
$string['aiactions_reject'] = 'לדחות';
$string['aiactions_rejected'] = 'נדחה. שום דבר לא בוצע.';
$string['aiactions_remember_1h'] = 'שעה אחת';
$string['aiactions_remember_for'] = 'לאשר ולזכור עבור {$a}:';
$string['aiactions_remember_once'] = 'רק הפעם';
$string['aiactions_remember_permanent'] = 'עד שאסיר';
$string['aiactions_remember_today'] = 'עד סוף היום';
$string['aiactions_remembered'] = 'האפליקציה לא תשאל שוב על זה עד שההרשאה תסתיים. אפשר להסיר אותה בדף "הרשאות ה-AI שלי".';
$string['aiactions_risk'] = 'סוג';
$string['aiactions_risk_destructive'] = 'משנה או מוחק נתונים';
$string['aiactions_risk_financial'] = 'כרוך בכסף';
$string['aiactions_scope_category'] = 'כל הפעולות שקשה לבטל (אף פעם לא פעולות שכרוכות בכסף)';
$string['aiactions_scope_tool'] = 'רק הפעולה הזו ({$a})';
$string['aiactions_status'] = 'מצב';
$string['aiactions_status_executed'] = 'בוצע';
$string['aiactions_status_executing'] = 'רץ עכשיו';
$string['aiactions_status_expired'] = 'פג תוקף';
$string['aiactions_status_failed'] = 'נכשל';
$string['aiactions_status_pending'] = 'מחכה לך';
$string['aiactions_status_rejected'] = 'נדחה';
$string['aiactions_summary'] = 'מה הסוכן ביקש';
$string['aiactions_technical'] = 'פרטים טכניים';
$string['aiactions_tool'] = 'כלי';
$string['aiactions_waiting'] = 'מחכות להחלטה שלך';
$string['aiactions_waiting_count'] = '{$a} פעולות AI מחכות לאישור שלך';
$string['aiactions_what'] = 'מה יקרה';
$string['aiconnect:standinggrant'] = 'לאפשר לאפליקציות AI לפעול בלי לשאול (הרשאות AI קבועות)';
$string['apps_add'] = 'אישור אפליקציה חדשה';
$string['apps_approve'] = 'אישור האפליקציה';
$string['apps_client_id'] = 'מזהה לקוח (Client ID):';
$string['apps_client_secret'] = 'סוד לקוח (Client secret):';
$string['apps_col_live'] = 'חיבורים פעילים';
$string['apps_col_name'] = 'שם האפליקציה';
$string['apps_col_scopes'] = 'רמות הרשאה שהאפליקציה רשאית לבקש';
$string['apps_col_type'] = 'סוג';
$string['apps_col_uris'] = 'כתובות חזרה (אחת בכל שורה)';
$string['apps_confidential'] = 'ליצור סוד לקוח (מומלץ ל-n8n ולאפליקציות שרת אחרות)';
$string['apps_created'] = 'האפליקציה אושרה. העתיקו עכשיו את הערכים האלה לאפליקציה.';
$string['apps_delete_confirm'] = 'למחוק את האפליקציה? כל החיבורים שלה ייפסקו מיד.';
$string['apps_deleted'] = 'האפליקציה נמחקה; {$a} טוקנים בוטלו.';
$string['apps_error_invalid_uris'] = 'לא התקבל: {$a}. יש להשתמש ב-https, או ב-http רק עבור 127.0.0.1 / localhost; בלי תווים כלליים ובלי #.';
$string['apps_error_name'] = 'יש לתת לאפליקציה שם.';
$string['apps_error_scopes'] = 'יש לבחור לפחות רמת הרשאה אחת.';
$string['apps_error_too_many'] = 'לכל היותר {$a} כתובות חזרה.';
$string['apps_error_uris'] = 'יש להזין לפחות כתובת חזרה אחת (https, או http עבור 127.0.0.1 / localhost).';
$string['apps_fact_authorize'] = 'כתובת ההרשאה (Authorization URL):';
$string['apps_fact_mcp'] = 'כתובת MCP:';
$string['apps_fact_pkce'] = 'PKCE: S256. זיהוי הלקוח: HTTP Basic או בגוף הבקשה.';
$string['apps_fact_token'] = 'כתובת הטוקן (Access token URL):';
$string['apps_heading'] = 'AI Connect - אפליקציות מאושרות';
$string['apps_intro'] = 'אפליקציות שמתחברות ב-OAuth אבל לא יודעות להציג את עצמן - למשל n8n - צריכות אישור כאן קודם. האפליקציה מתחברת לכתובת ה-MCP, המשתמש נכנס למודל ומאשר, ומאז האפליקציה פועלת רק בשם אותו משתמש ועם ההרשאות שלו. שום דבר אחר לא משתנה: פעולות מסוכנות עדיין ממתינות לאישור המשתמש.';
$string['apps_none'] = 'עדיין אין אפליקציות מאושרות.';
$string['apps_scope_delete'] = 'delete - מחיקה (עדיין באישור המשתמש)';
$string['apps_scope_read'] = 'read - קריאת קורסים, ציונים ותוכן';
$string['apps_scope_write'] = 'write - יצירה ושינוי';
$string['apps_secret_once'] = 'הסוד מוצג רק הפעם הזאת. נשמר ממנו רק גיבוב.';
$string['apps_type_public'] = 'ציבורית (PKCE)';
$string['apps_type_secret'] = 'עם סוד';
$string['apps_uris_help'] = 'העתיקו את כתובת ההפניה המדויקת שהאפליקציה מציגה, למשל https://n8n.example.com/rest/oauth2-credential/callback. רק https; http רק עבור 127.0.0.1 / localhost. עד 5.';
$string['confirm_generic'] = 'ביצוע הפעולה "{$a}"';
$string['confirm_user_message'] = '{$a} — עדיין לא בוצע כלום. פתחו את הקישור, בדקו את הפרטים ואשרו או דחו.';
$string['confirmation_autonomy'] = 'לאפשר למשתמשים לתת לסוכן לפעול בלי לשאול';
$string['confirmation_autonomy_desc'] = 'כשהאפשרות פעילה, משתמש יכול לסמן בדף פעולות AI "מעכשיו לאפשר לסוכן הזה להריץ את הכלי הזה בלי לשאול". כבו אותה כדי לדרוש אישור לכל קריאה.';
$string['confirmation_ttl'] = 'זמן לאישור (בשניות)';
$string['confirmation_ttl_desc'] = 'כמה זמן פעולה מחכה לאישור המשתמש לפני שתוקפה פג (60 עד 86400 שניות, ברירת מחדל 900).';
$string['eventaiactionconfirmed'] = 'פעולת AI אושרה על ידי המשתמש';
$string['eventaiactionrejected'] = 'פעולת AI נדחתה על ידי המשתמש';
$string['eventaiactionrequested'] = 'פעולת AI מחכה לאישור';
$string['eventgrantcreated'] = 'ניתנה הרשאת AI קבועה';
$string['eventgrantrefused'] = 'הרשאת AI קבועה נדחתה';
$string['eventgrantrevoked'] = 'הוסרה הרשאת AI קבועה';
$string['eventgrantused'] = 'פעולת AI רצה לפי הרשאה קבועה';
$string['grant_notice_manage'] = 'אם זה לא היית אתה, הסר את ההרשאה עכשיו: {$a}';
$string['grant_notice_subject'] = 'אפליקציית AI רשאית מעכשיו לפעול בלי לשאול אותך';
$string['grant_notice_until'] = 'עד: {$a}.';
$string['grant_sentence_category'] = '{$a} רשאית מעכשיו להריץ כל פעולה שקשה לבטל בלי לשאול אותך.';
$string['grant_sentence_tool'] = '{$a->client} רשאית מעכשיו להריץ את {$a->tool} בלי לשאול אותך.';
$string['grantreq_allow'] = 'לאשר';
$string['grantreq_code'] = 'ההרשאה ניתנה. העתק את הקוד החד-פעמי הזה לאפליקציה (תקף 5 דקות):';
$string['grantreq_conversation'] = 'השיחה הזו (24 שעות לכל היותר)';
$string['grantreq_denied'] = 'לא אישרת. שום דבר לא שונה.';
$string['grantreq_deny'] = 'לא לאשר';
$string['grantreq_heading'] = 'אפליקציית AI מבקשת הרשאה';
$string['grantreq_intro'] = '{$a} מבקשת לפעול באתר הזה בלי לשאול אותך בכל פעם.';
$string['grantreq_invalid'] = 'אי אפשר להשתמש בבקשת ההרשאה הזו ({$a}). שום דבר לא שונה.';
$string['grantreq_note'] = 'האפליקציה אף פעם לא מקבלת יותר ממה שמותר לך בעצמך. אפשר להסיר את ההרשאה בכל רגע בדף "הרשאות ה-AI שלי".';
$string['grants_category'] = 'לאפשר הרשאה ל"כל הפעולות שקשה לבטל"';
$string['grants_category_desc'] = 'משתמשים יכולים לתת הרשאה אחת שחלה על כל הכלים ההרסניים. פעולות שכרוכות בכסף אף פעם לא נכללות בה — הן ניתנות רק כלי־כלי.';
$string['grants_email'] = 'מייל על הרשאה חדשה';
$string['grants_email_desc'] = 'כבוי כברירת מחדל. המשתמש תמיד מקבל התראה ב-Moodle (הפעמון) כשאפליקציית AI מקבלת הרשאה; הדלקה שולחת גם מייל.';
$string['grants_enabled'] = 'לאפשר הרשאות קבועות חדשות';
$string['grants_enabled_desc'] = 'משתמשים יכולים לענות "אשר וזכור". כיבוי עוצר הרשאות חדשות; הקיימות ממשיכות לעבוד עד שיסתיימו או יוסרו (כדי לעצור אותן מיד — מתג החירום שלמטה).';
$string['grants_heading'] = 'הרשאות AI קבועות';
$string['grants_heading_desc'] = 'משתמשים שיש להם את היכולת "לאפשר לאפליקציות AI לפעול בלי לשאול" (local/aiconnect:standinggrant — מנהלים כברירת מחדל, וגם מנהלי האתר) יכולים לתת לאפליקציית AI להריץ פעולה שבדרך כלל דורשת את אישורם בלי לשאול — לשעה, עד סוף היום, לשיחה אחת או עד שיסירו. כל השאר מאשרים כל פעולה כזו אחת־אחת. הרשאה אף פעם לא נותנת יותר מההרשאות של המשתמש עצמו ב-Moodle. אפליקציות שחותמות על הבקשות שלהן (goldnat) יכולות גם להציג למשתמש כרטיס אישור בתוך האפליקציה.';
$string['grants_kill_switch'] = 'עצירת חירום: להתעלם מכל ההרשאות הקבועות';
$string['grants_kill_switch_desc'] = 'כשהמתג דלוק, אף הרשאה קבועה לא מכובדת: כל פעולה שואלת את המשתמש שוב. שום דבר לא נמחק; כיבוי המתג מחזיר אותן.';
$string['grants_never'] = 'כלים שתמיד שואלים';
$string['grants_never_desc'] = 'שמות כלים מלאים (אחד בשורה או מופרדים בפסיקים; "module.*" מכסה קבוצת כלים שלמה) שאף פעם לא ירוצו לפי הרשאה קבועה.';
$string['grants_permanent'] = 'לאפשר הרשאות "עד שאסיר"';
$string['grants_permanent_desc'] = 'כשכבוי, הרשאות מסתיימות אחרי שעה, בסוף היום או בסוף השיחה; הרשאות "עד שאסיר" קיימות נעצרות מיד.';
$string['info_mcp'] = 'כתובת MCP';
$string['info_mcp_help'] = 'הדביקו את הכתובת הזאת ב-Claude (הגדרות, מחברים, הוספת מחבר מותאם), ב-ChatGPT או בכל תוכנת MCP. אתם נכנסים למודל ומאשרים; הבינה המלאכותית פועלת רק עם ההרשאות שלכם.';
$string['mcp_cimd_enabled'] = 'לאפשר אפליקציות שמזוהות במסמך Client ID Metadata';
$string['mcp_cimd_enabled_desc'] = 'Claude ותוכנות MCP אחרות מזדהות במסמך שהן מפרסמות בכתובת https שלהן. האתר קורא אותו בצורה בטוחה ומקבל רק את כתובות החזרה שרשומות בו.';
$string['mcp_cimd_hosts'] = 'שרתי CIMD מותרים';
$string['mcp_cimd_hosts_desc'] = 'שרת אחד בכל שורה, למשל claude.ai. ריק = כל שרת.';
$string['mcp_enabled'] = 'נקודת MCP מרוחקת';
$string['mcp_enabled_desc'] = 'מאפשרת למשתמשים לחבר Claude,‏ ChatGPT,‏ n8n או תוכנת MCP אחרת בכתובת אחת. כל כלי פועל בשם המשתמש המחובר ועם ההרשאות שלו.';
$string['mcp_heading'] = 'נקודת MCP מרוחקת (Claude,‏ ChatGPT,‏ n8n)';
$string['mcp_heading_desc'] = 'כתובת MCP: {$a}. אפליקציות כמו n8n צריכות קודם להתווסף בדף האפליקציות המאושרות.';
$string['mcp_origins'] = 'מקורות דפדפן מותרים';
$string['mcp_origins_desc'] = 'מקור אחד בכל שורה, למשל https://app.example.com. ריק = האתר הזה בלבד. בקשות מדפי אינטרנט אחרים נדחות.';
$string['messageprovider:grantcreated'] = 'אפליקציית AI רשאית מעכשיו לפעול בשמך בלי לשאול';
$string['perm_add'] = 'הוספת כלל';
$string['perm_current'] = 'הרשאות בתוקף';
$string['perm_event_autonomy_granted'] = 'ניתנה הרשאה';
$string['perm_event_autonomy_revoked'] = 'הרשאה הוסרה';
$string['perm_event_grant_refused'] = 'הרשאה נדחתה';
$string['perm_event_grant_requested'] = 'אפליקציה ביקשה הרשאה';
$string['perm_event_grant_revoked_runtime'] = 'האפליקציה סיימה את ההרשאה';
$string['perm_event_grant_token_issued'] = 'ניתנה הרשאה לאפליקציה';
$string['perm_event_grant_token_refused'] = 'חיבור אחר ניסה להשתמש בהרשאה';
$string['perm_given'] = 'ניתנה';
$string['perm_heading'] = 'הרשאות ה-AI שלי';
$string['perm_history'] = 'שינויים אחרונים';
$string['perm_intro'] = 'אפליקציות AI שנתת להן לפעול בלי לשאול. כל הרשאה חלה על חיבור אחד ואף פעם לא על יותר ממה שמותר לך בעצמך. הסרת הרשאה — והאפליקציה שואלת שוב מהפעולה הבאה.';
$string['perm_killed'] = 'מנהל האתר השהה את כל ההרשאות הקבועות. כל פעולה שואלת אותך שוב.';
$string['perm_lastused'] = 'שימוש אחרון (פעמים)';
$string['perm_new'] = 'כלל חדש';
$string['perm_new_none'] = 'אין אפליקציית AI מחוברת, או שאין פעולה שדורשת את אישורך.';
$string['perm_no_capability'] = 'התפקיד שלך לא מאפשר הרשאות קבועות: אפליקציות AI שואלות אותך לפני כל פעולה שמשנה או מוחקת נתונים.';
$string['perm_none'] = 'אף אפליקציית AI לא רשאית לפעול בלי לשאול אותך.';
$string['perm_rule_added'] = 'הכלל נוסף.';
$string['perm_token_bound'] = 'נשמרת רק אצל האפליקציה';
$string['perm_until'] = 'עד';
$string['perm_until_revoked'] = 'עד שתסיר';
$string['perm_what'] = 'מה';
$string['pluginname'] = 'AI Connect for Moodle';
$string['privacy:metadata:local_aiconnect_audit'] = 'שורה אחת לכל קריאה של בינה מלאכותית לכלי דרך נקודת הכלים או נקודת ה-MCP (לא נשמרים ארגומנטים ולא תוצאות). נשמר 90 יום.';
$string['privacy:metadata:local_aiconnect_audit:channel'] = 'באיזו נקודה נעשה שימוש (rest או mcp).';
$string['privacy:metadata:local_aiconnect_audit:client_id'] = 'אפליקציית הבינה המלאכותית (לקוח OAuth) שביצעה את הקריאה.';
$string['privacy:metadata:local_aiconnect_audit:outcome'] = 'האם הקריאה רצה, המתינה לאישור המשתמש או נדחתה.';
$string['privacy:metadata:local_aiconnect_audit:timecreated'] = 'מתי בוצעה הקריאה.';
$string['privacy:metadata:local_aiconnect_audit:tool'] = 'הכלי שנקרא.';
$string['privacy:metadata:local_aiconnect_audit:user_id'] = 'המשתמש שבשמו פעלה הקריאה.';
$string['privacy:metadata:local_aiconnect_autonomy'] = 'הרשאות שמשתמש נתן ללקוח AI להריץ כלי אחד בלי לשאול.';
$string['privacy:metadata:local_aiconnect_autonomy:userid'] = 'המשתמש שנתן את ההרשאה.';
$string['privacy:metadata:local_aiconnect_conflog'] = 'היסטוריית שלבי האישור (בקשה, אישור, דחייה, ביצוע).';
$string['privacy:metadata:local_aiconnect_conflog:actorid'] = 'המשתמש שגרם לאירוע.';
$string['privacy:metadata:local_aiconnect_conflog:event'] = 'מה קרה.';
$string['privacy:metadata:local_aiconnect_conflog:ip'] = 'כתובת ה-IP של הבקשה.';
$string['privacy:metadata:local_aiconnect_conflog:userid'] = 'המשתמש שהפעולה שייכת לו.';
$string['privacy:metadata:local_aiconnect_grant'] = 'הרשאות קבועות שמשתמש נתן לאפליקציית AI לפעול בלי לשאול.';
$string['privacy:metadata:local_aiconnect_grant:clientid'] = 'החיבור של אפליקציית ה-AI.';
$string['privacy:metadata:local_aiconnect_grant:expires'] = 'מתי ההרשאה מסתיימת.';
$string['privacy:metadata:local_aiconnect_grant:lastusedip'] = 'כתובת ה-IP של השימוש האחרון.';
$string['privacy:metadata:local_aiconnect_grant:tool'] = 'הפעולה (או כל הפעולות שקשה לבטל) שההרשאה חלה עליה.';
$string['privacy:metadata:local_aiconnect_grant:userid'] = 'המשתמש שנתן את ההרשאה.';
$string['privacy:metadata:local_aiconnect_pending'] = 'פעולות שסוכן AI ביקש ושצריכות את אישור המשתמש.';
$string['privacy:metadata:local_aiconnect_pending:argsjson'] = 'פרטי הפעולה שהתבקשה.';
$string['privacy:metadata:local_aiconnect_pending:resultjson'] = 'תוצאת הפעולה אחרי שבוצעה.';
$string['privacy:metadata:local_aiconnect_pending:status'] = 'האם הפעולה מחכה, בוצעה, נדחתה או פג תוקפה.';
$string['privacy:metadata:local_aiconnect_pending:summary'] = 'המשפט שמוצג למשתמש.';
$string['privacy:metadata:local_aiconnect_pending:timecreated'] = 'מתי זה התבקש.';
$string['privacy:metadata:local_aiconnect_pending:timedecided'] = 'מתי המשתמש החליט.';
$string['privacy:metadata:local_aiconnect_pending:tool'] = 'הכלי שהסוכן רצה להריץ.';
$string['privacy:metadata:local_aiconnect_pending:userid'] = 'המשתמש שצריך לאשר.';
$string['trusted_runtimes'] = 'אפליקציות AI מהימנות';
$string['trusted_runtimes_desc'] = 'אפליקציות שמזוהות לפי החתימה הדיגיטלית של הבקשות שלהן (לא לפי החיבור), מופרדות בפסיקים. ברירת מחדל: goldnat. רק הן יכולות להציג למשתמש כרטיס אישור בתוך האפליקציה ולשמור הרשאות "זכור". ריק = המשתמשים תמיד מאשרים באתר הזה.';
