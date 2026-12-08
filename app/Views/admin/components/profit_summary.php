<?php /* Only included by the Admin Dashboard and Admin Sales Report. */ ?>
<section class="panel-section profit-overview" aria-label="Revenue and gross profit">
    <div class="panel-header"><div><h2>Revenue &amp; Gross Profit</h2><p class="muted-copy"><?= e($profitFilters['date_from']) ?> – <?= e($profitFilters['date_to']) ?> · PHT</p></div>
    <?php if ($profitSelectable ?? false): ?>
    <form method="get" action="<?= app_url('admin/dashboard') ?>" class="form-actions">
        <input type="hidden" name="trend_period" value="<?= e($chartAnalytics['trend_period']) ?>"><input type="hidden" name="products_period" value="<?= e($chartAnalytics['products_period']) ?>">
        <label>Profit period <select name="profit_period"><?php foreach (['today'=>'Today','week'=>'This Week','month'=>'This Month'] as $key=>$label): ?><option value="<?= e($key) ?>" <?= $profitFilters['period']===$key?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label><button class="small-button" type="submit">Apply</button>
    </form>
    <?php endif; ?></div>
    <div class="profit-summary">
        <article class="stat-card"><span class="stat-label">Revenue</span><strong class="report-metric" data-profit-metric="revenue"><?= e(IngredientCostService::money($profit['revenue'])) ?></strong><span class="muted-copy">Successful paid sales</span></article>
        <article class="stat-card"><span class="stat-label">Ingredient Cost</span><strong class="report-metric" data-profit-metric="ingredient_cost"><?= $profit['ingredient_cost']===null?'Unavailable':e(IngredientCostService::money($profit['ingredient_cost'])) ?></strong><span class="muted-copy">Historical cost of ingredients used</span></article>
        <article class="stat-card"><span class="stat-label">Gross Profit</span><strong class="report-metric" data-profit-metric="gross_profit"><?= $profit['gross_profit']===null?'Unavailable':e(IngredientCostService::money($profit['gross_profit'])) ?></strong><span class="muted-copy">Revenue less ingredient cost</span></article>
    </div>
    <?php if ($profit['uncosted_transactions']>0): ?><p class="cost-notice" role="status"><?= (int)$profit['uncosted_transactions'] ?> paid transaction(s) have missing ingredient cost snapshots. Ingredient Cost and Gross Profit are unavailable for this period. Setting current costs does not invent or change historical costs.</p><?php endif; ?>
    <p class="muted-copy">Revenue uses saved payment totals, including tax. Gross Profit excludes operating expenses.</p>
</section>
