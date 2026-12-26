<div
    class="fi-customer-order-quick-cart-boot"
    x-data
    x-init="$wire.mountAction('expandOrderCart')"
></div>

<style>
    .fi-customer-order-quick-edit .fi-page-header-main-ctn,
    .fi-customer-order-quick-edit .fi-sc-form,
    .fi-customer-order-quick-edit .fi-fo-component-ctn,
    .fi-customer-order-quick-edit .fi-cargo-order-cart__fab,
    .fi-customer-order-quick-edit .fi-cargo-order-cart__panel {
        display: none !important;
    }
</style>

<script>
    document.documentElement.classList.add('fi-customer-order-quick-edit');
    document.body?.classList.add('fi-customer-order-quick-edit');
</script>
