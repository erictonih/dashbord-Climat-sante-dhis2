<div class="page-head"><div><h1>Analyses climat-santé</h1><p class="muted">Corrélations mensuelles par commune et alertes statistiques détectées.</p></div><span class="badge">Pearson · décalage 0 à 3 mois</span></div>
<section class="card"><div class="filters">
<label>Maladie <select id="analyseMaladie"><option value="">Chargement…</option></select></label>
<label>Variable climatique <select id="analyseClimat"><option value="temperature">Température</option><option value="precipitation">Précipitations</option><option value="humidite">Humidité</option><option value="vent">Vent</option><option value="rayonnement">Rayonnement</option></select></label>
<label>Commune <input id="analyseCommune" list="analyseCommunes" placeholder="Toutes les communes"><datalist id="analyseCommunes"></datalist></label>
<label>Décalage (mois) <select id="analyseLag"><option value="0">0</option><option value="1">1</option><option value="2">2</option><option value="3">3</option></select></label>
<button type="button" class="btn btn-primary" id="lancerAnalyse">Analyser</button></div></section>
<section class="tiles" aria-label="Résultats de corrélation">
<article class="card tile"><h2>Coefficient de Pearson</h2><p class="value" id="analyseR">—</p><p class="muted sub" id="analyseInterpretation">Choisissez une maladie.</p></article>
<article class="card tile"><h2>Valeur p</h2><p class="value" id="analyseP">—</p><p class="muted sub">Seuil indicatif : p &lt; 0,05</p></article>
<article class="card tile"><h2>Observations</h2><p class="value" id="analyseN">—</p><p class="muted sub">Paires mensuelles utilisées</p></article>
<article class="card tile"><h2>Communes évaluées</h2><p class="value" id="analyseCommunesN">—</p><p class="muted sub">Agrégation sans pseudo-réplication</p></article></section>
<section class="grid"><article class="card wide"><h2>Corrélation par décalage</h2><div class="chart"><canvas id="graphLags" role="img" aria-label="Coefficient de corrélation selon le décalage en mois"></canvas></div></article>
<article class="card wide"><h2>Communes les plus corrélées</h2><div class="table-wrap"><table><thead><tr><th>Commune</th><th class="num">r</th><th class="num">p</th><th class="num">n</th></tr></thead><tbody id="analyseCommunes"><tr><td colspan="4" class="muted">En attente d’une analyse.</td></tr></tbody></table></div></article></section>
<section class="card"><div class="page-head"><div><h2>Alertes statistiques</h2><p class="muted">Anomalies sanitaires (z-score &gt; 2) et corrélations significatives (p &lt; 0,05).</p></div><button class="btn" type="button" id="actualiserAlertes">Actualiser</button></div>
<div class="table-wrap"><table><thead><tr><th>Type</th><th>Commune</th><th>Maladie / variable</th><th>Période</th><th>Signal</th><th>Date</th></tr></thead><tbody id="alertes"><tr><td colspan="6" class="muted">Chargement…</td></tr></tbody></table></div></section>