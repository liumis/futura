<div
    class="sticky top-0 z-50 w-full px-4 py-2 text-sm font-medium tracking-wide"
    style="background:#F2F2F2;border-bottom:1px solid #C9C9C9;border-left:3px solid #EB8027;color:#222222;font-family:'Jost',ui-sans-serif,system-ui,sans-serif;"
    role="status"
>
    <form method="POST" action="{{ route('impersonation.stop') }}" class="flex flex-wrap items-center justify-center gap-x-4 gap-y-2">
        @csrf
        <span>
            You are viewing the system as {{ $name }}@if (filled($email)) ({{ $email }})@endif.
            Actions are recorded in the activity log under your administrator account.
        </span>
        <button
            type="submit"
            class="inline-flex items-center rounded-md px-3 py-1 text-sm font-semibold"
            style="background:#222222;color:#ffffff;"
        >
            Return to your account
        </button>
    </form>
</div>
