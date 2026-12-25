<div class="fi-customer-order-package-counts fi-customer-order-package-counts--modal">
    <dl class="fi-customer-order-package-counts__list">
        <div>
            <dt>Number of packages</dt>
            <dd>{{ (int) ($packages ?? 0) }}</dd>
        </div>
        <div>
            <dt>Number of pallets</dt>
            <dd>{{ (int) ($palletes ?? 0) }}</dd>
        </div>
        <div>
            <dt>Reserve</dt>
            <dd>{{ (int) ($reserve ?? 0) }}</dd>
        </div>
    </dl>
</div>
