<x-layouts.admin>
  <x-admin.section tone="ink">
    <x-admin.heading :label="t('Announcements')" :description="t('Write a message everyone has to read and agree to before they can use the app again. Use it for news people must not miss.')">
      <x-slot:title>{{ t('News everyone') }} <span class="text-lime">{{ t('must read') }}</span></x-slot:title>
    </x-admin.heading>
  </x-admin.section>

  <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
    <x-admin.section tone="cream" class="lg:col-span-5">
      <form method="POST" action="/announcements" class="flex flex-col gap-6">
        @csrf
        <h2 class="text-3xl font-medium tracking-[-0.02em]">{{ t('New announcement') }}</h2>
        <x-admin.field :label="t('Title')" for="a-title">
          <x-admin.input tone="page" id="a-title" name="title" required maxlength="120" value="{{ old('title') }}" placeholder="{{ t('e.g. New lunch hours from Monday') }}" />
        </x-admin.field>
        <x-admin.field :label="t('Message')" for="a-message">
          <x-admin.textarea tone="page" id="a-message" name="message" required maxlength="2000" class="min-h-44" placeholder="{{ t('Write what people need to know.') }}">{{ old('message') }}</x-admin.textarea>
        </x-admin.field>
        <p class="text-[13px] text-mute">{{ t('Sent to every active user except super admins, door and kitchen accounts. They see it on their next page and cannot book or change anything until they click “I agree”.') }}</p>
        <div class="flex justify-end"><x-admin.btn type="submit" variant="dark"><x-lucide-megaphone />{{ t('Send announcement') }}</x-admin.btn></div>
        <p role="status" aria-live="polite" class="min-h-5 text-[13px] text-ink">{{ $status ? t($status) : '' }}</p>
      </form>
    </x-admin.section>

    <x-admin.section tone="cream" class="lg:col-span-7">
      <h2 class="text-2xl font-medium tracking-[-0.01em]">{{ t('Sent') }}</h2>
      @if (!count($items))
        <p class="mt-6 text-[15px] text-mute">{{ t('Nothing sent yet.') }}</p>
      @endif
      <ul class="mt-6 flex flex-col gap-3">
        @foreach ($items as $a)
          <li class="rounded-[20px] bg-page p-4">
            <div class="flex items-center justify-between gap-3 text-[12px] text-mute">
              <span>{{ $a['agreed'] }} / {{ $a['total'] }} {{ t('agreed') }}@unless ($a['active']) · {{ t('Withdrawn') }}@endunless</span>
              <time datetime="{{ $a['sentAt']->toIso8601String() }}" class="shrink-0">{{ $a['sentAt']->translatedFormat('j M, H:i') }}</time>
            </div>
            <p class="mt-2 text-[15px] font-medium" dir="auto">{{ $a['title'] }}</p>
            <p class="mt-1 whitespace-pre-line text-[13px] leading-relaxed text-mute" dir="auto">{{ $a['message'] }}</p>
            @if (count($a['waiting']))
              <details class="mt-3 text-[13px]">
                <summary class="cursor-pointer font-medium">{{ t('{count} have not agreed yet', ['count' => count($a['waiting'])]) }}</summary>
                <ul class="mt-2 max-h-48 overflow-y-auto text-mute">
                  @foreach ($a['waiting'] as $name)<li>{{ $name }}</li>@endforeach
                </ul>
              </details>
            @endif
            @if ($a['active'])
              <form method="POST" action="/announcements/{{ $a['id'] }}/stop" class="mt-3">
                @csrf
                <x-admin.btn type="submit" variant="soft">{{ t('Withdraw') }}</x-admin.btn>
              </form>
            @endif
          </li>
        @endforeach
      </ul>
    </x-admin.section>
  </div>
</x-layouts.admin>
