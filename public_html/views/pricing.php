<?php
/**
 * The plans page (/pricing): each subscription tier's offers, from
 * pricing_logic(). A theme replaces it with theme/{theme}/views/pricing.php.
 *
 * @version 1.0.1 - review F7: no invented 'most popular' card; the member's own plan is the one marked
 * @version 1.0.0
 */
require_once(PathHelper::getThemeFilePath('pricing_logic.php', 'logic'));
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));

$page_vars = process_logic(pricing_logic(array_merge($_GET, $params ?? [])));
$period = $page_vars['period'];

$page = new PublicPage();
$page->public_header([
    'is_valid_page' => $is_valid_page,
    'title' => 'Pricing',
]);

$button = function (array $plan): string {
    if ($plan['action'] === 'current') {
        return '<span class="btn btn-outline jy-pricing-cta" aria-disabled="true">Your current plan</span>';
    }
    $class = 'btn btn-primary jy-pricing-cta';
    $label = $plan['action'] === 'switch' ? 'Switch to this plan' : 'Choose This Plan';
    return '<a href="' . htmlspecialchars($plan['url'], ENT_QUOTES, 'UTF-8') . '" class="' . $class . '">' . $label . ' &#8250;</a>';
};
?>
<div class="jy-ui">

<section class="page-title bg-transparent">
    <div class="jy-container">
        <div class="page-title-row">
            <div class="page-title-content">
                <h1>Our Pricing Plans</h1>
                <span>Choose the perfect plan for your needs</span>
            </div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="/">Home</a></li>
                    <li class="breadcrumb-item active">Pricing</li>
                </ol>
            </nav>
        </div>
    </div>
</section>

<section class="jy-content-section">
    <div class="jy-container">

        <?php if ($page_vars['notice']): ?>
        <div class="alert alert-success" role="status"><?php echo $page_vars['notice']; ?></div>
        <?php endif; ?>

        <p class="jy-pricing-period">
            <?php if ($period === 'year'): ?>
            <a href="/pricing">Monthly</a> &middot; <strong>Yearly</strong>
            <?php else: ?>
            <strong>Monthly</strong> &middot; <a href="/pricing?page=year">Yearly</a>
            <?php endif; ?>
        </p>

        <div class="pricing grid-3 jy-pricing-grid">
            <?php foreach ($page_vars['plans'] as $plan): ?>
            <div class="jy-pricing-card<?php echo $plan['action'] === 'current' ? ' is-current' : ''; ?>">
                <?php if ($plan['action'] === 'current'): ?>
                <div class="jy-pricing-badge">YOUR PLAN</div>
                <?php endif; ?>

                <div class="jy-pricing-head">
                    <div class="jy-pricing-icon">&#11088;</div>
                    <h3 class="jy-pricing-name"><?php echo htmlspecialchars($plan['name'], ENT_QUOTES, 'UTF-8'); ?></h3>
                    <div class="jy-pricing-price">
                        <?php echo $plan['price'] . htmlspecialchars($plan['period_suffix'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <p class="jy-pricing-tier"><?php echo htmlspecialchars($plan['tier_name'], ENT_QUOTES, 'UTF-8'); ?></p>
                </div>

                <div class="jy-pricing-body">
                    <?php if ($plan['description'] !== ''): ?>
                    <div class="jy-pricing-desc"><?php echo $plan['description']; ?></div>
                    <?php endif; ?>
                    <div class="jy-pricing-spacer"></div>
                    <?php echo $button($plan); ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <?php if (!$page_vars['plans']): ?>
        <p>No plans are offered for this period.</p>
        <?php endif; ?>

        <div class="jy-pricing-help">
            <h4 class="jy-pricing-help-title">Need Help Choosing?</h4>
            <p class="jy-pricing-help-text">Not sure which plan is right for you? Our team is here to help you find the perfect solution for your needs.</p>
            <div class="jy-pricing-help-actions">
                <a href="/contact" class="btn btn-primary">Contact Us</a>
            </div>
        </div>

    </div>
</section>

</div>
<?php
$page->public_footer(['track' => true]);
