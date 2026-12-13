@php
    $user = auth()->user();
    if (! $user || ! method_exists($user, 'isAdmin') || ! $user->isAdmin()) {
        return;
    }
    $configured = filled(config('dindex.api_key'));
    $v = (string) (@filemtime(public_path('css/rush-agent.css')) ?: time());
    $locale = app()->getLocale() === 'ar' ? 'ar' : 'en';
    $config = [
        'csrf' => csrf_token(),
        'name' => (string) str((string) $user->name)->trim()->before(' '),
        'hideThinking' => true,
        'routes' => [
            'chat' => route('admin.agent.chat'),
            'voice' => route('admin.agent.voice'),
            'conversations' => route('admin.agent.conversations'),
            'messages' => route('admin.agent.messages', ['conversation' => '__ID__']),
            'inbox' => route('admin.agent.inbox'),
            'inboxAck' => route('admin.agent.inbox.ack'),
        ],
    ];
@endphp

<link rel="stylesheet" href="{{ asset('css/rush-agent.css') }}?v={{ $v }}">

<button type="button" class="ra-fab" data-ra-toggle aria-expanded="false" aria-controls="ra-drawer">
    <span class="ra-fab-icon" aria-hidden="true">✦</span>
    <span class="ra-fab-label">{{ $locale === 'ar' ? 'اسأل الذكاء الاصطناعي' : 'Ask AI' }}</span>
    <span class="ra-fab-badge" data-ra-badge hidden>1</span>
</button>

<div class="ra-overlay" data-ra-overlay hidden></div>

<aside id="ra-drawer" class="ra-drawer" data-rush-agent data-config='@json($config)' hidden>
    @unless ($configured)
        <div class="ra-banner">⚠️ {{ __('admin.agent.not_configured') }}</div>
    @endunless

    <header class="ra-drawer-head">
        <div class="ra-drawer-brand">
            <div class="ra-orb ra-orb-sm"></div>
            <div class="ra-head-text">
                <strong>{{ $locale === 'ar' ? 'اسأل الذكاء الاصطناعي' : 'Ask AI' }}</strong>
                <span><i class="ra-dot"></i>{{ $locale === 'ar' ? 'مساعد Rush' : 'Rush assistant' }}</span>
            </div>
        </div>
        <div class="ra-drawer-actions">
            <button type="button" class="ra-icon-btn" data-toggle-side title="{{ $locale === 'ar' ? 'المحادثات' : 'Chats' }}">☰</button>
            <button type="button" class="ra-icon-btn" data-new-chat title="{{ $locale === 'ar' ? 'محادثة جديدة' : 'New chat' }}">＋</button>
            <button type="button" class="ra-icon-btn" data-ra-close aria-label="close">✕</button>
        </div>
    </header>

    <div class="ra-drawer-body">
        <aside class="ra-side">
            <div class="ra-side-head">
                <span>{{ $locale === 'ar' ? 'المحادثات' : 'Conversations' }}</span>
                <button type="button" class="ra-icon-btn" data-new-chat>＋</button>
            </div>
            <div class="ra-list"><div class="ra-list-empty">…</div></div>
        </aside>

        <section class="ra-main">
            <div class="ra-log" aria-live="polite"></div>
            <div class="ra-composer-wrap">
                <div class="ra-replying" hidden>
                    <span></span>
                    <button type="button" aria-label="close">✕</button>
                </div>
                <form class="ra-composer" data-mode="voice">
                    <textarea class="ra-input" rows="1" dir="auto"
                              placeholder="{{ $locale === 'ar' ? 'اسأل عن الطلبات، السائقين، التذاكر…' : 'Ask about orders, drivers, tickets…' }}"></textarea>
                    <button type="button" class="ra-action" data-composer-action aria-label="{{ $locale === 'ar' ? 'مكالمة صوتية' : 'Voice call' }}">
                        <svg class="ra-ico-mic" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true">
                            <path fill="currentColor" d="M12 14a3 3 0 0 0 3-3V7a3 3 0 1 0-6 0v4a3 3 0 0 0 3 3Zm5-3a5 5 0 0 1-10 0H5a7 7 0 0 0 6 6.9V21h2v-3.1A7 7 0 0 0 19 11h-2Z"/>
                        </svg>
                        <svg class="ra-ico-send" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true">
                            <path fill="currentColor" d="M3.4 20.4 21 12 3.4 3.6 3.4 10.2 16 12 3.4 13.8z"/>
                        </svg>
                    </button>
                </form>
                <p class="ra-foot">{{ $locale === 'ar' ? 'أي تغيير على البيانات يحتاج تأكيدك.' : 'Changes wait for your confirmation.' }}</p>
            </div>
        </section>
    </div>

    <div class="ra-call" hidden data-state="connecting">
        <div class="ra-call-card">
            <div class="ra-call-orb"><span></span><span></span><span></span></div>
            <div class="ra-call-status"></div>
            <div class="ra-call-step"></div>
            <div class="ra-call-captions"></div>
            <div class="ra-call-confirm" hidden>
                <div class="ra-confirm-title">⚠️ {{ $locale === 'ar' ? 'هذا الإجراء يحتاج موافقتك' : 'This action needs your approval' }}</div>
                <div class="ra-call-confirm-tool"></div>
                <dl class="ra-confirm-args"></dl>
                <div class="ra-confirm-buttons">
                    <button type="button" class="ra-btn ra-btn-primary" data-yes>{{ $locale === 'ar' ? 'تأكيد' : 'Confirm' }}</button>
                    <button type="button" class="ra-btn ra-btn-ghost" data-no>{{ $locale === 'ar' ? 'رفض' : 'Decline' }}</button>
                </div>
            </div>
            <div class="ra-call-buttons">
                <button type="button" class="ra-btn ra-btn-ghost" data-call-mute>🎙️</button>
                <button type="button" class="ra-btn ra-btn-danger" data-call-end>📞 {{ $locale === 'ar' ? 'إنهاء' : 'End' }}</button>
            </div>
        </div>
    </div>
</aside>

@foreach (['core', 'markdown', 'turn', 'chat', 'voice', 'boot', 'drawer'] as $file)
    <script src="{{ asset('js/rush-agent/'.$file.'.js') }}?v={{ $v }}"></script>
@endforeach
