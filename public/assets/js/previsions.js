'use strict';
(() => {
  const { el, get, toast } = App, $ = id => document.getElementById(id);
  const n = (v,d=1) => v == null ? '—' : Number(v).toLocaleString('fr-FR',{maximumFractionDigits:d});
  const css = name => getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  let chart;
  async function filters() {
    const r=await get('/api/dashboard/filters');
    $('forecastMaladie').replaceChildren(...(r.maladies.length?r.maladies.map(x=>el('option',{value:x},x)):[el('option',{value:''},'Aucune maladie')]));
    $('forecastCommunes').replaceChildren(...r.communes.map(x=>el('option',{value:x})));
  }
  async function run() {
    const maladie=$('forecastMaladie').value;
    if(!maladie){toast('Aucune maladie disponible.','error');return;}
    const r=await get('/api/v1/forecast',{maladie,commune:$('forecastCommune').value.trim(),horizon:$('forecastHorizon').value});
    $('forecastOrigin').textContent=r.origin||'—'; $('forecastMae').textContent=n(r.mae); $('forecastRmse').textContent=n(r.rmse); $('forecastN').textContent=n(r.n_test,0);
    $('forecastWarnings').replaceChildren(...(r.avertissements||[]).map(w=>el('div',{class:'notice'},w)));
    $('forecastRows').replaceChildren(...(r.previsions.length?r.previsions.map(f=>el('tr',{},el('td',{},f.mois),el('td',{class:'num'},n(f.valeur)),el('td',{class:'num'},n(f.bas)),el('td',{class:'num'},n(f.haut)),el('td',{},f.modele))):[el('tr',{},el('td',{colspan:5,class:'muted'},'Prévision indisponible : historique insuffisant.'))]));
    chart?.destroy();
    const history=r.historique||[], forecasts=r.previsions||[];
    const labels=[...history.map(x=>x.mois),...forecasts.map(x=>x.mois)];
    const actual=[...history.map(x=>x.valeur),...forecasts.map(()=>null)];
    const low=[...history.map(()=>null),...forecasts.map(x=>x.bas)];
    const high=[...history.map(()=>null),...forecasts.map(x=>x.haut)];
    const predicted=[...history.map(()=>null),...forecasts.map(x=>x.valeur)];
    chart=new Chart($('graphForecast'),{type:'line',data:{labels,datasets:[
      {label:'Cas observés',data:actual,borderColor:css('--series-1'),backgroundColor:css('--series-1'),pointRadius:2,tension:.2},
      {label:'Borne basse 95 %',data:low,borderColor:'transparent',pointRadius:0,fill:false},
      {label:'Borne haute 95 %',data:high,borderColor:css('--series-3'),backgroundColor:'rgba(0,184,148,.12)',pointRadius:0,fill:'-1'},
      {label:'Prévision',data:predicted,borderColor:css('--series-2'),backgroundColor:css('--series-2'),borderDash:[6,4],pointRadius:3,tension:.2}
    ]},options:{responsive:true,maintainAspectRatio:false,interaction:{mode:'index',intersect:false},scales:{x:{grid:{display:false}},y:{beginAtZero:true}},plugins:{legend:{position:'bottom'}}}});
  }
  $('lancerForecast').addEventListener('click',()=>run().catch(e=>toast(e.message,'error')));
  filters().then(run).catch(e=>toast(e.message,'error'));
})();