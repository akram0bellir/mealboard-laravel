<div data-announcement class="fixed inset-0 z-[70] flex items-end justify-center bg-ink/70 p-3 backdrop-blur-sm sm:items-center" role="alertdialog" aria-modal="true" aria-labelledby="announcement-title">
  <div class="flex max-h-[92vh] w-full max-w-lg flex-col rounded-section bg-page p-6 text-ink shadow-xl sm:p-8">
    <span class="flex size-12 shrink-0 items-center justify-center rounded-full bg-ink">
      <x-lucide-megaphone class="size-5 text-lime" aria-hidden="true" />
    </span>
    <h2 id="announcement-title" class="mt-4 text-2xl font-medium tracking-[-0.01em]">
      {{ count($items) === 1 ? t('Important announcement') : t('{count} important announcements', ['count' => count($items)]) }}
    </h2>
    <p class="mt-1 text-[14px] text-muted-light">{{ t('Please read this and click “I agree” to continue.') }}</p>
    <div class="mt-4 flex min-h-0 flex-col gap-3 overflow-y-auto">
      @foreach ($items as $a)
        <article class="rounded-card bg-cream p-4">
          <h3 class="text-[16px] font-medium" dir="auto">{{ $a['title'] }}</h3>
          <p class="mt-2 whitespace-pre-line text-[15px] leading-relaxed" dir="auto">{{ $a['message'] }}</p>
        </article>
      @endforeach
    </div>
    <form method="POST" action="/announcements/agree" class="mt-6 flex">
      @csrf
      <button type="submit" autofocus class="h-12 flex-1 rounded-full bg-lime px-6 text-[15px] font-medium text-ink transition-transform hover:scale-[1.02]">{{ t('I agree') }}</button>
    </form>
  </div>
</div>
<script>
  // Nothing behind the popup can be reached with the keyboard until the person agrees.
  document.querySelectorAll('body > *:not([data-announcement])').forEach(function (el) { el.inert = true; });
</script>
