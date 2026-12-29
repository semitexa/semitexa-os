// Terminal app: run console skills by name. The skill list arrives in
// #terminal-skills, a JSON data block the handler fills.
var SKILLS = JSON.parse(document.getElementById('terminal-skills').textContent);
// The double-submit CSRF token (the readable XSRF-TOKEN cookie), echoed as
// X-CSRF-Token: without it a signed-in POST was answered 403.
function csrfToken(){var m=document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);return m?decodeURIComponent(m[1]):'';}
var out=document.getElementById('out'), cmd=document.getElementById('cmd'), chips=document.getElementById('chips');
function esc(s){return String(s==null?'':s).replace(/[&<>]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;'}[c]})}
SKILLS.forEach(function(s){var b=document.createElement('span');b.className='chip';b.textContent=s.name;b.title=s.summary||'';b.onclick=function(){cmd.value=s.name;cmd.focus()};chips.appendChild(b)});
function line(html){out.innerHTML+='\n'+html;out.scrollTop=out.scrollHeight}
async function run(name){
  name=(name||'').trim(); if(!name) return;
  line('<span class="cmd">&gt; '+esc(name)+'</span>');
  if(!SKILLS.some(function(s){return s.name===name})){ line('<span class="err">'+esc(say('unknown',{name:name}))+'</span>'); return; }
  line('<span class="muted">'+esc(say('running'))+'</span>');
  try{
    var r=await fetch('/os/terminal/run',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:JSON.stringify({skill:name})});
    var d=await r.json();
    if(d.exit_code===undefined){ line('<span class="err">'+esc(whyNot(r.status, d, say('not-run')))+'</span>'); return; } // refused before the command
    var o=(d.output||'').replace(/\s+$/,'');
    line(o?esc(o):'<span class="muted">'+esc(say('no-output'))+'</span>');
    if(d.error) line('<span class="err">'+esc(d.error)+'</span>');
    line('<span class="muted">'+esc(say('exit',{code:d.exit_code==null?'?':d.exit_code}))+'</span>');
  }catch(e){ line('<span class="err">'+esc(say('no-answer'))+'</span>'); }
}
cmd.addEventListener('keydown',function(e){ if(e.key==='Enter'){ var v=cmd.value; cmd.value=''; run(v); } });
