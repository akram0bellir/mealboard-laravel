@php
    $icons = ['breakfast' => 'coffee', 'lunch' => 'sun', 'dinner' => 'moon'];
    $open = $day !== null;
    $deadline = $rules->deadlineLabel();
    $closeAt = sprintf('%02d:00', $closeHour);
@endphp
<x-layouts.app>
  <x-page-frame>
    <main class="flex flex-col gap-6">
      <div class="contents">
        <x-hero-slab>
          <x-top-bar />
          <div class="relative z-10 grid gap-10 pt-14 sm:pt-20 lg:grid-cols-12 lg:items-end">
            <div class="reveal flex flex-col gap-4 lg:col-span-7">
              <x-pill-label dark>{{ t('Seat pool') }}</x-pill-label>
              <h1 class="text-balance text-4xl font-medium leading-[1.05] tracking-[-0.02em] sm:text-[56px]">
                @if ($open)
                  {{ \App\Support\Days::format($day, true) }}
                @else
                  {{ t('The pool is closed') }}
                @endif
              </h1>
              <p class="max-w-[52ch] text-[17px] leading-relaxed text-muted-dark">
                @if ($open)
                  {{ t('The order is already final. If you cannot come, give up your meal. If you did not book, ask for one. At {hour} the first meal given up goes to the first person who asked.', ['hour' => $closeAt]) }}
                @else
                  {{ t('It opens at {deadline} and closes at {hour} on the meal day. It works on one day at a time.', ['deadline' => $deadline, 'hour' => $closeAt]) }}
                @endif
              </p>
              @if ($open)
                <p class="flex w-fit items-center gap-2 rounded-full bg-ink-3 px-5 py-2.5 text-[15px] font-medium">
                  <x-lucide-clock class="size-4" aria-hidden="true" />
                  {{ t('Open until {time}', ['time' => $closes->format('H:i')]) }}
                </p>
              @endif
            </div>
          </div>
        </x-hero-slab>

        <x-cream-slab :label="t('Seat pool')">
          @if (!$on)
            <p class="rounded-card bg-page p-6 text-[15px] text-muted-light">{{ t('The seat pool is not open for you.') }}</p>
          @elseif (!$open)
            <div class="flex flex-col gap-3 rounded-card bg-page p-6 text-[15px]">
              <p class="font-medium">{{ t('Nothing to do right now.') }}</p>
              @if ($next)
                <p class="text-muted-light">{{ t('Next: {date}. Opens {opens}, closes {closes}.', ['date' => \App\Support\Days::format($next['day'], true), 'opens' => $next['opens']->translatedFormat('l H:i'), 'closes' => $next['closes']->translatedFormat('l H:i')]) }}</p>
              @endif
              <a href="/week" class="mt-2 flex h-11 w-fit items-center rounded-full bg-cream px-5 text-[14px] font-medium transition-colors hover:bg-cream-deep">{{ t('Back to the week') }}</a>
            </div>
          @else
            <ul class="flex flex-col gap-4">
              @foreach ($meals as $m)
                <li class="flex flex-col gap-4 rounded-card p-6 {{ in_array($m['state'], ['booked', 'offered'], true) ? 'bg-booked' : 'bg-page' }}">
                  <div class="flex items-start justify-between gap-3">
                    <div class="flex items-center gap-3">
                      @icon($icons[$m['meal']], 'size-5 shrink-0', ['aria-hidden' => 'true'])
                      <div class="flex flex-col">
                        <h2 class="text-xl font-medium">{{ $m['label'] }}</h2>
                        @if ($m['dish'] !== '')<span dir="auto" class="text-[14px] text-muted-light">{{ $m['dish'] }}</span>@endif
                      </div>
                    </div>
                    @if ($m['state'] === 'booked')
                      <span class="shrink-0 rounded-full bg-booked-ink px-3 py-1 text-[13px] font-medium text-page">{{ t('Booked') }}</span>
                    @elseif ($m['state'] === 'offered')
                      <span class="shrink-0 rounded-full bg-lime px-3 py-1 text-[13px] font-medium text-ink">{{ t('Given up · waiting') }}</span>
                    @elseif ($m['state'] === 'requested')
                      <span class="shrink-0 rounded-full bg-lime px-3 py-1 text-[13px] font-medium text-ink">{{ t('In the queue') }}</span>
                    @endif
                  </div>

                  <div class="flex flex-wrap items-center gap-3">
                    @if ($m['state'] === 'booked')
                      <a href="/seats/offer?meal={{ $m['meal'] }}" class="flex h-11 items-center gap-2 rounded-full bg-lime px-5 text-[14px] font-medium text-ink transition-transform duration-200 hover:scale-[1.02]">
                        <x-lucide-armchair class="size-4" aria-hidden="true" />{{ t('Give up my meal') }}
                      </a>
                    @elseif ($m['state'] === 'ask')
                      <a href="/seats/request?meal={{ $m['meal'] }}" class="flex h-11 items-center gap-2 rounded-full bg-ink px-5 text-[14px] font-medium text-page transition-transform duration-200 hover:scale-[1.02]">
                        <x-lucide-armchair class="size-4" aria-hidden="true" />{{ t('Book from pool') }}
                      </a>
                    @elseif (in_array($m['state'], ['offered', 'requested'], true))
                      <a href="/seats/withdraw?meal={{ $m['meal'] }}" class="flex h-11 items-center rounded-full bg-cream px-5 text-[14px] font-medium transition-colors hover:bg-cream-deep">{{ t('Take it back') }}</a>
                    @else
                      <p class="text-[14px] text-muted-light">{{ $m['note'] }}</p>
                    @endif
                    @if ($m['state'] !== 'offered' && $m['state'] !== 'booked')
                      <span class="text-[13px] text-muted-light">{{ $m['free'] > 0 ? t('{count} meal(s) given up and still free', ['count' => $m['free']]) : t('No meal given up yet') }}</span>
                    @endif
                  </div>
                </li>
              @endforeach
            </ul>
          @endif
        </x-cream-slab>
      </div>
    </main>
  </x-page-frame>

  @if (!empty($dialog))
    <x-week.dialog :dialog="$dialog" />
  @endif
</x-layouts.app>
