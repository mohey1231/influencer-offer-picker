"""Build the self-hosted copy for outmark.sa/influencers-offer/ into server/dist.

The pages in the repo root keep working on GitHub Pages with Supabase. This build swaps every outside
dependency for files on our own server: the PHP API instead of Supabase, local copies of the JS libraries
and the fonts instead of CDNs and Google Fonts.
Run:  python server/build.py
"""
import re, shutil, sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SRV = ROOT / "server"
OUT = SRV / "dist"

def sub1(s, old, new, label):
    n = s.count(old)
    if n != 1:
        sys.exit(f"build: expected 1 match for {label}, found {n}")
    return s.replace(old, new)

def common(s, name):
    # Google Fonts -> local
    s = re.sub(r'<link rel="preconnect" href="https://fonts\.(googleapis|gstatic)\.com"[^>]*>\n?', "", s)
    s, n = re.subn(r'<link rel="stylesheet" href="https://fonts\.googleapis\.com/css2[^"]*">', "", s)
    if not n:
        sys.exit(f"build: no font link in {name}")
    s = re.sub(r"</title>(\r?\n)", r'</title>\1<link rel="stylesheet" href="fonts/fonts.css">\1', s, count=1)
    if 'href="fonts/fonts.css"' not in s:
        sys.exit(f"build: no title line in {name}")
    # no Supabase library on the server copy
    s = re.sub(r'<script src="https://cdn\.jsdelivr\.net/npm/@supabase/[^"]*"></script>\n?', "", s)
    return s

def build_index():
    s = (ROOT / "index.html").read_text(encoding="utf-8")
    s = common(s, "index")
    s = sub1(s, "https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js", "vendor/xlsx.full.min.js", "xlsx")
    s = sub1(s, "https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js", "vendor/jspdf.umd.min.js", "jspdf")
    s = sub1(s, "https://cdn.jsdelivr.net/npm/exceljs@4.4.0/dist/exceljs.min.js", "vendor/exceljs.min.js", "exceljs")
    s = sub1(s, "if(window.supabase)window.__infConnect=initDb;else initDb();", "window.__infConnect=initDb;", "connect")
    # replace the Supabase login script (the last <script> block) with the server one
    start = s.index("<script>\n// ---------- login (Supabase Auth)")
    end = s.index("</script>", start) + len("</script>")
    api = (SRV / "login-api.js").read_text(encoding="utf-8")
    s = s[:start] + "<script>\n" + api + "</script>" + s[end:]
    return s

SHIM = """const API=async(a,body)=>{try{const r=await fetch("api/?a="+a,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-Inf":"1"},body:JSON.stringify(body)});
  let j=null;try{j=await r.json();}catch(e){}return r.ok?{data:j&&j.data,error:null}:{data:null,error:(j&&j.error)||{message:"HTTP "+r.status}};}
  catch(e){return {data:null,error:{message:String(e&&e.message||e)}};}};"""

def build_request():
    s = common((ROOT / "request.html").read_text(encoding="utf-8"), "request")
    s = re.sub(r'const SUPA_URL="[^"]*",\s*SUPA_KEY="[^"]*";\n', "", s)
    s = sub1(s, 'const sb=window.supabase?window.supabase.createClient(SUPA_URL,SUPA_KEY,{auth:{persistSession:false,autoRefreshToken:false,storageKey:"req-form"}}):null;',
             SHIM + '\nconst sb={from:()=>({insert:row=>API("request",{id:row.id,data:row.data})})};', "request sb")
    return s

def build_approve():
    s = common((ROOT / "approve.html").read_text(encoding="utf-8"), "approve")
    s = re.sub(r'const SUPA_URL="[^"]*",\s*SUPA_KEY="[^"]*";\n', "", s)
    s = sub1(s, 'const sb=window.supabase?window.supabase.createClient(SUPA_URL,SUPA_KEY,{auth:{persistSession:false,autoRefreshToken:false,storageKey:"appr-form"}}):null;',
             SHIM + '\nconst sb={rpc:(fn,args)=>API(fn,args)};', "approve sb")
    return s

FAPI = """const FAPI=async(a,body,q)=>{try{const r=await fetch("api/?a="+a+(q||""),body===undefined?{credentials:"same-origin"}:{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-Inf":"1"},body:JSON.stringify(body)});
  let j=null;try{j=await r.json();}catch(e){}return r.ok?{data:j,error:null,status:r.status}:{data:null,error:(j&&j.error)||{message:"HTTP "+r.status},status:r.status};}
  catch(e){return {data:null,error:{message:"network: "+String(e&&e.message||e)},status:0};}};
const FMUST=async(a,b,q)=>{const r=await FAPI(a,b,q);if(r.error){if(r.status===401&&S.me)location.reload();const e=new Error(r.error.message);e.code=r.error.code;throw e;}return r.data;};"""

FIN_STORE = """  const fv={};
  return {
    async list(col){const d=await FMUST("fin_docs",undefined,"&col="+col);return d.rows;},
    async set(col,id,data){await FMUST("fin_set",{col,id,data});},
    async del(col,id){await FMUST("fin_del",{col,id});},
    live(onFin){ // someone else saved: checked every few seconds while the tab is open
      const poll=async()=>{if(document.hidden)return;const r=await FAPI("fin_vers");if(r.status===401&&S.me)return location.reload();if(!r.data)return;
        for(const [c,v] of Object.entries(r.data.vers)){if(fv[c]!==undefined&&fv[c]!==v)onFin(c);fv[c]=v;}};
      poll();setInterval(poll,5000);document.addEventListener("visibilitychange",()=>{if(!document.hidden)onFin(null);});},
    async accounts(){const d=await FMUST("fin_users");return d.users;}};
})();"""

FIN_LOGIN = """else{
  async function gate(){
    const r=await FAPI("fin_state");
    if(r.error){show($("gErr"),"الاتصال ضعيف أو مقطوع. نحاول تلقائيًا…");setTimeout(gate,4000);return;}
    show($("gErr"));setup=!!r.data.setup;
    if(r.data.me)return enter(r.data.me);
    S.me=null;document.body.classList.add("locked");$("gate").hidden=false;
    $("gTitle").textContent=setup?"إعداد حساب المسؤول":"الإدارة المالية للحملات";
    $("gSub").textContent=setup?"للمرة الأولى فقط: اسم المستخدم admin ثابت، اختر له كلمة مرور. بعد الدخول أضف باقي المستخدمين من «الصلاحيات».":"ادخل باسم المستخدم وكلمة المرور الخاصين بالإدارة المالية.";
    $("gPass2Wrap").hidden=!setup;$("gPass").autocomplete=setup?"new-password":"current-password";
    $("gGo").textContent=setup?"حفظ كلمة المرور والدخول":"دخول";
    if(setup)$("gUser").value="admin";$("gUser").readOnly=setup;}
  function enter(u){S.me=u;$("meName").textContent=u.username;document.body.classList.remove("locked");$("gate").hidden=true;$("gPass").value="";$("gPass2").value="";show($("gErr"));start();}
  $("gForm").addEventListener("submit",async e=>{e.preventDefault();show($("gErr"));
    const user=setup?"admin":String($("gUser").value||"").trim().toLowerCase(),pass=$("gPass").value;
    if(!user||!pass)return show($("gErr"),"اكتب اسم المستخدم وكلمة المرور.");
    if(setup&&pass.length<8)return show($("gErr"),"يجب أن تكون كلمة المرور 8 أحرف أو أكثر.");
    if(setup&&pass!==$("gPass2").value)return show($("gErr"),"كلمتا المرور غير متطابقتين.");
    const go=$("gGo"),label=go.textContent;go.disabled=true;go.textContent="جارٍ الدخول…";
    const r=await FAPI("fin_login",{user,pass});go.disabled=false;go.textContent=label;
    if(r.error)return show($("gErr"),authErr(r.error));setup=false;enter(r.data.me);});
  $("signOut").addEventListener("click",async()=>{await FAPI("fin_logout",{});location.reload();});
  gate();
}
"""

def build_finance():
    s = common((ROOT / "finance.html").read_text(encoding="utf-8"), "finance")
    s = sub1(s, "https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js", "vendor/xlsx.full.min.js", "fin xlsx")
    s = re.sub(r'const SUPA_URL="[^"]*",\s*SUPA_KEY="[^"]*",\s*DOMAIN="fin\.picker\.local";[^\n]*\n', 'const DOMAIN="fin.picker.local";\n', s)
    s = sub1(s, "let sb=null;\n", "let sb=null;\n" + FAPI + "\n", "fin api")
    a = s.index('  return {\n    async list(col){const {data,error}=await sb.from("fin_docs")')
    b = s.index("})();", a) + len("})();")
    s = s[:a] + FIN_STORE + s[b:]
    s = sub1(s, 'const {error}=await sb.rpc("fin_remove_user",{target:user});', 'const {error}=await FAPI("fin_user_del",{user});', "fin del")
    a = s.index('      const ins=await sb.from("fin_accounts").insert(')
    b = s.index('if(r.error){await sb.rpc("fin_undo_new_user",{target:user});throw r.error;}', a) + len('if(r.error){await sb.rpc("fin_undo_new_user",{target:user});throw r.error;}')
    s = s[:a] + '      const r=await FAPI("fin_user_add",{user,pass,role});if(r.error)throw new Error(r.status===409?"duplicate":r.error.message);' + s[b:]
    s = sub1(s, 'const {error}=await sb.rpc("fin_set_password",{target:user,new_password:pw});', 'const {error}=await FAPI("fin_user_pw",{user,pass:pw});', "fin pw")
    a = s.index('else if(!window.supabase){show($("gErr")')
    b = s.index("window.__fin=", a)
    s = s[:a] + FIN_LOGIN + s[b:]
    return s

def main():
    if OUT.exists():
        shutil.rmtree(OUT)
    (OUT / "api").mkdir(parents=True)
    pages = {"index.html": build_index(), "request.html": build_request(), "approve.html": build_approve(), "finance.html": build_finance()}
    for name, html in pages.items():
        bad = re.findall(r"supabase\.co|supabase-js|window\.supabase|SUPA_|googleapis|gstatic|cdnjs|jsdelivr", html, re.I)
        if bad:
            sys.exit(f"build: {name} still mentions {sorted(set(bad))}")
        (OUT / name).write_text(html, encoding="utf-8", newline="\n")
    shutil.copytree(SRV / "vendor", OUT / "vendor")
    shutil.copytree(SRV / "fonts", OUT / "fonts")
    for f in ("index.php", ".htaccess"):
        shutil.copy(SRV / "api" / f, OUT / "api" / f)
    (OUT / ".htaccess").write_text(
        "Options -Indexes\n<IfModule mod_headers.c>\n  <FilesMatch \"\\.html$\">\n    Header set Cache-Control \"no-cache\"\n  </FilesMatch>\n</IfModule>\n",
        encoding="utf-8", newline="\n")
    print("built", OUT, sorted(p.name for p in OUT.iterdir()))

if __name__ == "__main__":
    main()
