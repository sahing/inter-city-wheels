@extends('layouts.notifications')

@section('content')
<main class="notifications-page">
    <div class="notifications-page-heading">
        <div>
            <p class="notifications-eyebrow">YOUR ACCOUNT</p>
            <h1>Notifications</h1>
            <p>Review trip, booking, and account updates. Unread notifications are protected from bulk deletion.</p>
        </div>
        <div class="notifications-unread-count" aria-live="polite">
            <strong>{{ number_format($unreadCount) }}</strong>
            <span>unread</span>
        </div>
    </div>

    @if (session('status'))
        <div class="notifications-status" role="status">{{ session('status') }}</div>
    @endif

    @if ($notifications->isEmpty())
        <div class="notifications-empty">
            <span class="material-symbols-outlined" aria-hidden="true">notifications_none</span>
            <h2>You're all caught up</h2>
            <p>New notifications will appear here.</p>
        </div>
    @else
        <form id="notifications-bulk-delete-form" method="POST" action="{{ route('notifications.bulkDelete') }}" onsubmit="return confirmNotificationDeletion()">
            @csrf
            <input type="hidden" name="page" value="{{ $notifications->currentPage() }}">
        </form>

        <div class="notifications-toolbar">
            <label class="notifications-select-all">
                <input type="checkbox" id="notifications-select-read" onchange="toggleReadNotificationSelection(this.checked)">
                <span>Select read on this page</span>
            </label>
            <span id="notifications-selected-count" class="notifications-selection-count">0 selected</span>
            <button type="submit" form="notifications-bulk-delete-form" id="notifications-delete-selected" class="btn btn-outline-danger" disabled>
                <span class="material-symbols-outlined" aria-hidden="true">delete</span>
                Delete selected read
            </button>
        </div>

        <section class="notifications-list" aria-label="Your notifications">
            @foreach ($notifications as $notification)
                @php
                    $data = is_array($notification->data) ? $notification->data : [];
                    $actionUrl = trim((string) ($data['action_url'] ?? ''));
                    $actionHost = parse_url($actionUrl, PHP_URL_HOST);
                    $actionScheme = parse_url($actionUrl, PHP_URL_SCHEME);
                    $isInternalAction = (str_starts_with($actionUrl, '/') && !str_starts_with($actionUrl, '//'))
                        || ($actionHost && strtolower($actionHost) === strtolower(request()->getHost()) && in_array(strtolower((string) $actionScheme), ['http', 'https'], true));
                @endphp
                <article class="notifications-card {{ $notification->read_at ? 'is-read' : 'is-unread' }}">
                    <div class="notifications-card-select">
                        <input
                            type="checkbox"
                            class="notification-read-checkbox"
                            name="notification_ids[]"
                            value="{{ $notification->id }}"
                            form="notifications-bulk-delete-form"
                            aria-label="Select read notification: {{ $data['title'] ?? 'Notification' }}"
                            onchange="updateReadNotificationSelection()"
                            {{ $notification->read_at ? '' : 'disabled' }}>
                    </div>
                    <div class="notifications-card-icon" aria-hidden="true">
                        <span class="material-symbols-outlined">{{ ($data['category'] ?? '') === 'wallet' ? 'account_balance_wallet' : (($data['category'] ?? '') === 'bidding' ? 'local_offer' : 'notifications') }}</span>
                    </div>
                    <div class="notifications-card-content">
                        <div class="notifications-card-title-row">
                            <h2>{{ $data['title'] ?? 'Notification' }}</h2>
                            <span class="notifications-read-status {{ $notification->read_at ? 'is-read' : 'is-unread' }}">
                                {{ $notification->read_at ? 'Read' : 'Unread' }}
                            </span>
                        </div>
                        @if (!empty($data['message']))
                            <p>{{ $data['message'] }}</p>
                        @endif
                        <div class="notifications-card-meta">
                            <time datetime="{{ $notification->created_at?->toIso8601String() }}">
                                {{ $notification->created_at?->diffForHumans() ?? 'Just now' }}
                            </time>
                            @if ($isInternalAction && !empty($data['action_label']))
                                <a href="{{ $actionUrl }}">{{ $data['action_label'] }}</a>
                            @endif
                        </div>
                    </div>
                    @unless ($notification->read_at)
                        <form method="POST" action="{{ route('notifications.markRead', $notification->id) }}" class="notifications-mark-read-form">
                            @csrf
                            <input type="hidden" name="page" value="{{ $notifications->currentPage() }}">
                            <button type="submit" class="btn btn-outline">Mark read</button>
                        </form>
                    @endunless
                </article>
            @endforeach
        </section>

        <nav class="notifications-pagination" aria-label="Notification pages">
            @if ($notifications->previousPageUrl())
                <a class="btn btn-outline" href="{{ $notifications->previousPageUrl() }}">Previous</a>
            @else
                <span></span>
            @endif
            <span>Page {{ $notifications->currentPage() }}</span>
            @if ($notifications->nextPageUrl())
                <a class="btn btn-outline" href="{{ $notifications->nextPageUrl() }}">Next</a>
            @else
                <span></span>
            @endif
        </nav>
    @endif
</main>

<script>
    window.IS_NOTIFICATION_PAGE = true;

    function updateReadNotificationSelection() {
        const checkboxes = Array.from(document.querySelectorAll('.notification-read-checkbox:not(:disabled)'));
        const selected = checkboxes.filter((checkbox) => checkbox.checked);
        const count = document.getElementById('notifications-selected-count');
        const deleteButton = document.getElementById('notifications-delete-selected');
        const selectAll = document.getElementById('notifications-select-read');

        if (count) count.textContent = `${selected.length} selected`;
        if (deleteButton) deleteButton.disabled = selected.length === 0;
        if (selectAll) {
            selectAll.checked = checkboxes.length > 0 && selected.length === checkboxes.length;
            selectAll.indeterminate = selected.length > 0 && selected.length < checkboxes.length;
        }
    }

    function toggleReadNotificationSelection(checked) {
        document.querySelectorAll('.notification-read-checkbox:not(:disabled)').forEach((checkbox) => {
            checkbox.checked = checked;
        });
        updateReadNotificationSelection();
    }

    function confirmNotificationDeletion() {
        const count = document.querySelectorAll('.notification-read-checkbox:checked').length;
        return count > 0 && window.confirm(`Delete ${count} selected read notification(s)? This cannot be undone.`);
    }
</script>
@endsection
