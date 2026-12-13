<x-filament-panels::page>
    <div class="ra-page-hint">
        <div class="ra-orb ra-orb-lg"></div>
        <h2>{{ app()->getLocale() === 'ar' ? 'اسأل الذكاء الاصطناعي' : 'Ask AI' }}</h2>
        <p>{{ app()->getLocale() === 'ar'
            ? 'افتح الزر العائم في زاوية الشاشة للدردشة مع المساعد — لم يعد موجودًا في القائمة الجانبية.'
            : 'Use the floating Ask AI button in the corner — it is no longer in the sidebar.' }}</p>
    </div>
</x-filament-panels::page>
