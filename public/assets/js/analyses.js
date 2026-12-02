'use strict';
(() => {
  const { el, get, toast } = App, $ = id => document.getElementById(id);
  const n = (v,d=2) => v == null ? '—' : Number(v).toLocaleString('fr-FR',{maximumFractionDigits:d});
  const css = name => getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  let chart;
  async function loadFilters() {
    const r=await get('/api/dashboard/filters');
    $('analyseMaladie').replaceChildren(...(r.maladies.length?r.maladies.map(x=>el('option',{value:x},x)):[el('option',{value:''},'Aucune maladie')]));
    $('analyseCommunes').replaceChildren(...r.communes.map(x=>el('option',{value:x})));
  }
  async function analyse() {
    if (!$('analyseMaladie').value) { toast('Aucune maladie disponible dans les données.','error'); return; }
    const r=await get('/api/correlation',{maladie:$('analyseMaladie').value,climat:$('analyseClimat').value,commune:$('analyseCommune').value.trim(),maxLag:3,lag:Number($('analyseLag').value)});
    $('analyseR').textContent=n(r.global?.r); $('analyseP').textContent=n(r.global?.p,4);
    $('analyseN').textContent=n(r.global?.n,0); $('analyseCommunesN').textContent=n(r.per_commune?.length,0);
    $('analyseInterpretation').textContent=r.interpretation||'Association statistique, pas une preuve de causalité.';
    $('analyseCommunes').replaceChildren(...(r.per_commune?.length?r.per_commune.map(x=>el('tr',{},el('td',{},x.commune),el('td',{class:'num'},n(x.r)),el('td',{class:'num'},n(x.p,4)),el('td',{class:'num'},n(x.n,0)))):[el('tr',{},el('td',{colspan:4,class:'muted'},'Pas assez de données communes pour cette sélection.'))]));
    chart?.destroy();
    chart=new Chart($('graphLags'),{type:'bar',data:{labels:(r.lags||[]).map(x=>'+'+x.lag+' mois'),datasets:[{label:'Pearson r',data:(r.lags||[]).map(x=>x.r),backgroundColor:css('--series-1'),borderRadius:5}]},options:{responsive:true,maintainAspectRatio:false,scales:{y:{min:-1,max:1,grid:{color:css('--line')},ticks:{color:css('--muted')}},x:{grid:{display:false},ticks:{color:css('--muted')}}},plugins:{legend:{display:false}}}});
  }
  async function alerts() {
    const body=$('alertes'); body.replaceChildren(el('tr',{},el('td',{colspan:6,class:'muted'},'Chargement…')));
    try { const r=await get('/api/v1/alerts',{limit:100});
      body.replaceChildren(...(r.alerts.length?r.alerts.map(a=>el('tr',{},el('td',{},el('span',{class:'badge'},a.type==='anomaly'?'Anomalie':'Corrélation')),el('td',{},a.commune||'—'),el('td',{},(a.maladie||'—')+' · '+(a.indicator||'—')),el('td',{},a.period||'—'),el('td',{},a.z_score!=null?'z = '+n(a.z_score):a.correlation!=null?'r = '+n(a.correlation)+' · p = '+n(a.p_value,4):'—'),el('td',{},a.created_at||'—'))):[el('tr',{},el('td',{colspan:6,class:'muted'},'Aucune alerte disponible.'))]));
    } catch(e) { body.replaceChildren(el('tr',{},el('td',{colspan:6,class:'muted'},e.message))); }
  }
  $('lancerAnalyse').addEventListener('click',()=>analyse().catch(e=>toast(e.message,'error')));
  $('actualiserAlertes').addEventListener('click',alerts);
  loadFilters().then(analyse).catch(e=>toast(e.message,'error')); alerts();
})();