// ---------- login + team database on OutMark's own server (api/index.php + MySQL) ----------
(function(){
"use strict";
const $=id=>document.getElementById(id);
const esc=s=>String(s??"").replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));
const USER_RE=/^[a-z0-9][a-z0-9._-]{2,29}$/;
const normUser=u=>String(u||"").trim().toLowerCase();
const logo=document.querySelector("#app .brand");if(logo)$("gateBrand").append(...[...logo.querySelectorAll("img")].map(n=>n.cloneNode(true)));
const show=(el,msg)=>{el.textContent=msg||"";el.hidden=!msg;};
let setup=false,me=null,connected=false;
const ROLES={admin:"مدير",member:"فريق المؤثرين",viewer:"عضو",manager:"مدير حملات"};
window.__infMe=()=>me;

// every call: {data} or {error:{message,code},status}; never throws
async function api(a,body,q){
  try{const r=await fetch("api/?a="+a+(q||""),body===undefined?{credentials:"same-origin"}:
      {method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-Inf":"1"},body:JSON.stringify(body)});
    let j=null;try{j=await r.json();}catch(e){}
    if(!r.ok)return {error:(j&&j.error)||{message:"HTTP "+r.status,code:String(r.status)},status:r.status};
    return {data:j,status:r.status};
  }catch(e){return {error:{message:"network: "+(e&&e.message||e),code:"net"},status:0};}
}
const must=async(a,b,q)=>{const r=await api(a,b,q);if(r.error){if(r.status===401)signedOut();const e=new Error(r.error.message);e.code=r.error.code;e.status=r.status;throw e;}return r.data;};
function signedOut(){if(me){me=null;location.reload();}}

// ---------- team database: same collection/doc interface the page used with Supabase ----------
function teamDb(){
  const subs=new Map(),timers=new Map(),vers={};
  async function emit(col){const set=subs.get(col);if(!set||!set.size)return;
    try{const d=await must("docs",undefined,"&col="+col);vers[col]=d.ver;
      const snap={metadata:{fromCache:false},docs:d.rows.map(r=>({id:r.id,data:()=>r.data}))};
      set.forEach(x=>x.ok(snap));}
    catch(e){set.forEach(x=>x.err&&x.err(e));}}
  const soon=col=>{clearTimeout(timers.get(col));timers.set(col,setTimeout(()=>emit(col),150));};
  const newId=()=>"c"+Date.now().toString(36)+Math.random().toString(36).slice(2,6);
  const ref=(col,id)=>({id,
    async set(data){await must("set",{col,id,data});soon(col);},
    async delete(){await must("del",{col,id});soon(col);},
    onSnapshot(ok,err){return coll(col).onSnapshot(snap=>{const d=snap.docs.find(x=>x.id===id);ok({exists:!!d,data:()=>d&&d.data()});},err);}});
  const coll=col=>({doc:id=>ref(col,id||newId()),
    onSnapshot(ok,err){if(!subs.has(col))subs.set(col,new Set());const x={ok,err};subs.get(col).add(x);emit(col);return()=>subs.get(col).delete(x);}});
  // someone else saved → refetch that collection (checked every few seconds while the tab is open)
  async function poll(){if(document.hidden||!subs.size)return;
    const r=await api("vers");if(r.status===401)return signedOut();if(!r.data)return;
    for(const [c,v] of Object.entries(r.data.vers))if(subs.has(c)&&vers[c]!==undefined&&vers[c]!==v)soon(c);}
  setInterval(poll,5000);
  document.addEventListener("visibilitychange",()=>{if(!document.hidden)subs.forEach((_,k)=>soon(k));});
  window.addEventListener("focus",()=>subs.forEach((_,k)=>soon(k)));
  return {collection:coll,doc:path=>{const [c,i]=path.split("/");return ref(c,i);},
    async rpc(fn,args){const r=await api(fn,args);return r.error?{error:r.error}:{data:r.data&&r.data.data,error:null};},
    files:{ // private: members only, opened through a link that lasts 5 minutes
      async put(path,file){const fd=new FormData();fd.append("file",file);
        const r=await fetch("api/?a=file_put&path="+encodeURIComponent(path),{method:"POST",credentials:"same-origin",headers:{"X-Inf":"1"},body:fd});
        if(!r.ok){let j=null;try{j=await r.json();}catch(e){}throw new Error((j&&j.error&&j.error.message)||"upload failed");}},
      async url(path){const d=await must("file_url",undefined,"&path="+encodeURIComponent(path));return new URL(d.url,location.href).href;},
      async del(path){await must("file_del",{path});}}};
}

function authErr(e){const m=String(e&&e.message||e||"");
  if(/Invalid login credentials/i.test(m))return"اسم المستخدم أو كلمة المرور غير صحيحة.";
  if(/duplicate/i.test(m))return"اسم المستخدم هذا موجود بالفعل.";
  if(/PASSWORD_TOO_SHORT/i.test(m))return"كلمة المرور قصيرة. استخدم 8 أحرف أو أكثر.";
  if(/rate limit|too many/i.test(m))return"محاولات كثيرة. انتظر بضع دقائق ثم حاول مجددًا.";
  if(/network|fetch/i.test(m))return"تعذّر الاتصال بالخادم. تأكد من الإنترنت.";
  return"حدث خطأ: "+m;}

function gateText(){
  $("gTitle").textContent=setup?"إعداد حساب المسؤول":"تسجيل الدخول";
  $("gSub").textContent=setup?"للمرة الأولى فقط: اسم المستخدم admin، اختر له كلمة مرور.":"ادخل باسم المستخدم وكلمة المرور اللذين أعطاهما لك المسؤول.";
  $("gPass2Wrap").hidden=!setup;$("gPass").autocomplete=setup?"new-password":"current-password";
  $("gGo").textContent=setup?"حفظ كلمة المرور والدخول":"دخول";
  if(setup&&!$("gUser").value)$("gUser").value="admin";
}
function lock(){me=null;document.body.classList.add("locked");$("gate").hidden=false;gateText();}
function enter(user){
  // a campaign manager only reads their campaigns and approves them internally: the page is read-only for them too
  me=user;const ro=me.role==="viewer"||me.role==="manager";document.body.classList.toggle("viewer",ro);document.body.classList.toggle("manager",me.role==="manager");
  $("viewNote").hidden=!ro;if(me.role==="manager")$("viewNote").textContent="حسابك لمتابعة الحملات التي أنت معتمدها الداخلي. الحملة التي تحتاج اعتمادك مكتوب عليها «تحتاج اعتمادك»: افتحها واعتمد كل مؤثر أو ارفضه.";$("meName").textContent=me.username;$("meName").title=ROLES[me.role]||"";
  $("openUsers").hidden=me.role!=="admin";
  document.body.classList.remove("locked");$("gate").hidden=true;$("gPass").value="";$("gPass2").value="";show($("gErr"));
  if(!connected&&window.__infConnect){connected=true;window.__infConnect(teamDb());}
}
// a dropped connection never signs anyone out: it tries again by itself
let tries=0;
async function start(){
  const r=await api("state");
  if(r.error){show($("gErr"),"الاتصال ضعيف أو مقطوع. نحاول تلقائيًا…");lock();setTimeout(start,Math.min(2000*(++tries),15000));return;}
  tries=0;show($("gErr"));setup=!!r.data.setup;
  if(r.data.me)enter(r.data.me);else lock();
}
window.addEventListener("online",()=>{if(!me)start();});

$("gForm").addEventListener("submit",async e=>{
  e.preventDefault();show($("gErr"));show($("gOk"));
  const user=normUser($("gUser").value),pass=$("gPass").value;
  if(!USER_RE.test(user))return show($("gErr"),"اكتب اسم المستخدم صحيحًا.");
  if(!pass)return show($("gErr"),"اكتب كلمة المرور.");
  if(setup&&pass.length<8)return show($("gErr"),"يجب أن تكون كلمة المرور 8 أحرف أو أكثر.");
  if(setup&&pass!==$("gPass2").value)return show($("gErr"),"كلمتا المرور غير متطابقتين.");
  const go=$("gGo"),label=go.textContent;go.disabled=true;go.textContent="جارٍ الدخول…";
  const r=await api("login",{user,pass});
  go.disabled=false;go.textContent=label;
  if(r.error)return show($("gErr"),authErr(r.error));
  setup=false;enter(r.data.me);
});
$("signOut").addEventListener("click",async()=>{await api("logout",{});location.reload();}); // reload drops the team data from memory

// ---------- users panel (admins only; the server enforces it too) ----------
function genPass(){const a="abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789",r=new Uint32Array(10);crypto.getRandomValues(r);return[...r].map(x=>a[x%a.length]).join("");}
function openUsers(open){$("usersPanel").hidden=!open;$("openUsers").setAttribute("aria-expanded",open);
  if(open){loadUsers();show($("uMade"));if(!$("uPass").value)$("uPass").value=genPass();$("usersPanel").scrollIntoView({behavior:"smooth",block:"nearest"});}}
$("openUsers").addEventListener("click",()=>openUsers($("usersPanel").hidden));
$("closeUsers").addEventListener("click",()=>openUsers(false));
$("uGen").addEventListener("click",()=>{$("uPass").value=genPass();});
async function loadUsers(){
  const r=await api("users");
  if(r.error)return show($("uErr"),"تعذّر تحميل المستخدمين: "+r.error.message);
  show($("uErr"));
  $("uList").innerHTML=r.data.users.map(u=>{const self=me&&u.username===me.username;
    return `<div class="urow" data-user="${esc(u.username)}"><span class="em">${esc(u.username)}${self?' <small style="color:var(--muted);font-weight:500">(أنت)</small>':""}</span>
      ${self?`<span class="role admin">${ROLES[u.role]||""}</span>`:`<select class="sel rsel" data-act="role" aria-label="صلاحية ${esc(u.username)}">${Object.entries(ROLES).map(([k,l])=>`<option value="${k}"${u.role===k?" selected":""}>${l}</option>`).join("")}</select>`}
      <button class="btn sm ghost" data-act="pw">تغيير كلمة المرور</button>
      <button class="btn sm ghost danger" data-act="del"${self?" disabled title=\"لا يمكنك حذف نفسك\"":""}>حذف</button></div>`;}).join("");
}
$("uForm").addEventListener("submit",async e=>{
  e.preventDefault();show($("uErr"));show($("uMade"));
  const user=normUser($("uName").value),pass=$("uPass").value,role=$("uRole").value;
  if(!USER_RE.test(user))return show($("uErr"),"اسم المستخدم من 3 إلى 30 حرفًا: أحرف إنجليزية صغيرة أو أرقام أو . - _ ويبدأ بحرف أو رقم.");
  if(pass.length<8)return show($("uErr"),"يجب أن تكون كلمة المرور 8 أحرف أو أكثر.");
  const b=$("uAdd");b.disabled=true;b.textContent="جارٍ الإضافة…";
  const r=await api("user_add",{user,pass,role});
  b.disabled=false;b.textContent="إضافة مستخدم";
  if(r.error)return show($("uErr"),r.status===409?"اسم المستخدم هذا موجود بالفعل.":"تعذّرت الإضافة: "+authErr(r.error));
  $("uMade").innerHTML=`أُنشئ المستخدم. أعطه هذه البيانات: <span>اسم المستخدم <code>${esc(user)}</code></span><span>كلمة المرور <code>${esc(pass)}</code></span>`;$("uMade").hidden=false;
  $("uName").value="";$("uPass").value=genPass();$("uRole").value="viewer";loadUsers();
});
function armed(btn,label,armedLabel){
  if(btn.dataset.armed&&Date.now()-btn.dataset.armed<3000){delete btn.dataset.armed;btn.textContent=label;return true;}
  btn.dataset.armed=Date.now();btn.textContent=armedLabel;setTimeout(()=>{if(btn.dataset.armed){delete btn.dataset.armed;btn.textContent=label;}},3000);return false;}
$("uList").addEventListener("change",async e=>{const s=e.target.closest("[data-act=role]");if(!s)return;const user=s.closest(".urow").dataset.user;
  show($("uErr"));show($("uMade"));s.disabled=true;
  const r=await api("user_role",{user,role:s.value});s.disabled=false;
  if(r.error){await loadUsers();return show($("uErr"),"تعذّر تغيير الصلاحية: "+r.error.message);}
  $("uMade").textContent=`صلاحية ${user} الآن: ${ROLES[s.value]}. تظهر له بعد تحديث الصفحة.`;$("uMade").hidden=false;});
$("uList").addEventListener("click",async e=>{
  const b=e.target.closest("[data-act]");if(!b)return;const row=b.closest(".urow"),user=row.dataset.user;
  if(b.dataset.act==="del"){if(!armed(b,"حذف","متأكد؟ اضغط مجددًا"))return;
    const r=await api("user_del",{user});
    if(r.error)return show($("uErr"),"تعذّر الحذف: "+r.error.message);show($("uMade"));loadUsers();}
  else if(b.dataset.act==="pw"){
    const open=row.querySelector(".pw");if(open){open.remove();return;}
    row.insertAdjacentHTML("beforeend",`<div class="pw"><input class="inp" dir="ltr" value="${genPass()}" aria-label="كلمة المرور الجديدة لـ ${esc(user)}"><button class="btn sm primary" data-act="pwsave">حفظ</button><button class="btn sm ghost" data-act="pw">إلغاء</button></div>`);}
  else if(b.dataset.act==="pwsave"){
    const pass=row.querySelector(".pw .inp").value;
    if(pass.length<8)return show($("uErr"),"يجب أن تكون كلمة المرور 8 أحرف أو أكثر.");
    b.disabled=true;
    const r=await api("user_pw",{user,pass});
    b.disabled=false;
    if(r.error)return show($("uErr"),"تعذّر تغيير كلمة المرور: "+authErr(r.error));
    show($("uErr"));row.querySelector(".pw").remove();
    $("uMade").innerHTML=`تغيّرت كلمة المرور. <span>اسم المستخدم <code>${esc(user)}</code></span><span>كلمة المرور الجديدة <code>${esc(pass)}</code></span>`;$("uMade").hidden=false;}
});
start();
})();
