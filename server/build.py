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


def main():
    if OUT.exists():
        shutil.rmtree(OUT)
    (OUT / "api").mkdir(parents=True)
    pages = {"index.html": build_index(), "request.html": build_request(), "approve.html": build_approve()}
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
