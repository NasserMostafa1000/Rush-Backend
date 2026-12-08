<x-filament-panels::page>
    @php($v = '20261208')
    <link rel="stylesheet" href="{{ asset('css/rush-agent.css') }}?v={{ $v }}">

    @unless ($configured)
        <div class="ra-banner">⚠️ {{ __('admin.agent.not_configured') }}</div>
    @endunless

    <div class="ra" data-rush-agent data-config='@json($config)'>
        <aside class="ra-side">
            <div class="ra-side-head">
                <span>{{ app()->getLocale() === 'ar' ? 'المحادثات' : 'Conversations' }}</span>
                <button type="button" class="ra-icon-btn" data-new-chat title="{{ app()->getLocale() === 'ar' ? 'محادثة جديدة' : 'New chat' }}">＋</button>
            </div>
            <div class="ra-list"><div class="ra-list-empty">…</div></div>
        </aside>

        <section class="ra-main">
            <header class="ra-head">
                <button type="button" class="ra-icon-btn ra-only-mobile" data-toggle-side>☰</button>
                <div class="ra-orb ra-orb-sm"></div>
                <div class="ra-head-text">
                    <strong>{{ __('admin.agent.title') }}</strong>
                    <span><i class="ra-dot"></i>{{ app()->getLocale() === 'ar' ? 'متصل · D-INDEX' : 'Online · D-INDEX' }}</span>
                </div>
                <div class="ra-head-actions">
                    <button type="button" class="ra-btn ra-btn-ghost" data-new-chat>＋ {{ app()->getLocale() === 'ar' ? 'جديدة' : 'New' }}</button>
                    <button type="button" class="ra-btn ra-btn-primary" data-call-start>🎙️ {{ app()->getLocale() === 'ar' ? 'مكالمة صوتية' : 'Voice call' }}</button>
                </div>
            </header>

            <div class="ra-log" aria-live="polite"></div>

            <div class="ra-replying" hidden><span></span><button type="button" aria-label="close">✕</button></div>
            <form class="ra-composer">
                <textarea class="ra-input" rows="1" dir="auto"
                          placeholder="{{ app()->getLocale() === 'ar' ? 'اكتب رسالتك… (Enter للإرسال، Shift+Enter لسطر جديد)' : 'Write a message… (Enter to send, Shift+Enter for a new line)' }}"></textarea>
                <button type="button" class="ra-icon-btn ra-mic" data-call-start title="Voice">🎙️</button>
                <button type="submit" class="ra-send" aria-label="send">
                    <svg viewBox="0 0 24 24" width="20" height="20"><path fill="currentColor" d="M3.4 20.4 21 12 3.4 3.6 3.4 10.2 16 12 3.4 13.8z"/></svg>
                </button>
            </form>
            <p class="ra-foot">{{ app()->getLocale() === 'ar' ? 'كل تغيير في البيانات يحتاج تأكيدك قبل التنفيذ.' : 'Every change to your data waits for your confirmation.' }}</p>
        </section>

        <div class="ra-call" hidden data-state="connecting">
            <div class="ra-call-card">
                <div class="ra-call-orb"><span></span><span></span><span></span></div>
                <div class="ra-call-status"></div>
                <div class="ra-call-step"></div>
                <div class="ra-call-captions"></div>
                <div class="ra-call-confirm" hidden>
                    <div class="ra-confirm-title">⚠️ {{ app()->getLocale() === 'ar' ? 'هذا الإجراء يحتاج موافقتك' : 'This action needs your approval' }}</div>
                    <div class="ra-call-confirm-tool"></div>
                    <dl class="ra-confirm-args"></dl>
                    <div class="ra-confirm-buttons">
                        <button type="button" class="ra-btn ra-btn-primary" data-yes>{{ app()->getLocale() === 'ar' ? 'تأكيد' : 'Confirm' }}</button>
                        <button type="button" class="ra-btn ra-btn-ghost" data-no>{{ app()->getLocale() === 'ar' ? 'رفض' : 'Decline' }}</button>
                    </div>
                </div>
                <div class="ra-call-buttons">
                    <button type="button" class="ra-btn ra-btn-ghost" data-call-mute>🎙️</button>
                    <button type="button" class="ra-btn ra-btn-danger" data-call-end>📞 {{ app()->getLocale() === 'ar' ? 'إنهاء المكالمة' : 'End call' }}</button>
                </div>
            </div>
        </div>
    </div>

    @foreach (['core', 'markdown', 'turn', 'chat', 'voice', 'boot'] as $file)
        <script src="{{ asset('js/rush-agent/'.$file.'.js') }}?v={{ $v }}"></script>
    @endforeach
</x-filament-panels::page>
