<div class="aw-modal ap-overlay rc-overlay" id="printModal" data-tw-ready="1" hidden>
 <div class="aw-dialog ap-dialog rc-card rc-print" role="dialog" aria-modal="true" aria-labelledby="printModalTitle">
  <header class="aw-dialog-head rc-head">
    <div class="rc-brand">
      <span class="rc-symbol"><i class="fas fa-print" aria-hidden="true"></i></span>
      <div class="rc-title"><span class="rc-kicker">Academic output</span><h2 id="printModalTitle" tabindex="-1">Academic record preview</h2></div>
    </div>
    <button class="aw-close rc-close" type="button" data-ap-close aria-label="Close print options"><i class="fas fa-xmark" aria-hidden="true"></i></button>
  </header>
  <div class="aw-identity" id="apIdentity"></div>
  <div class="ap-body"><div class="ap-settings">
   <fieldset><legend>Document type</legend>
    <label class="ap-choice"><input type="radio" name="apDocument" value="term" checked><span><strong>Semester grade record</strong><small>Subjects, final grades, and term GWA</small></span></label>
    <label class="ap-choice"><input type="radio" name="apDocument" value="all"><span><strong>Complete academic history</strong><small>All recorded terms and cumulative GWA</small></span></label>
   </fieldset>
   <h3>Academic period</h3><div class="ap-period"><label>School year<select id="apYear"></select></label><label>Semester<select id="apSemester"></select></label></div>
   <p id="apScope" class="ap-scope">Only this school year and semester will be included.</p>
   <h3>Output</h3><div class="ap-output"><span><i class="fa-solid fa-print" aria-hidden="true"></i> Print / Save as PDF</span></div>
  </div><aside class="ap-summary"><h3>Print summary</h3><dl id="apSummary"></dl><p id="apWarning" class="ap-warning"></p></aside></div>
  <footer class="aw-modal-footer rc-foot"><small>Internal academic record preview.</small><div><button type="button" class="btn btn-light" data-ap-close>Cancel</button><button type="button" class="btn btn-primary" id="apPrint">Open print preview <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button></div></footer>
 </div>
</div>
