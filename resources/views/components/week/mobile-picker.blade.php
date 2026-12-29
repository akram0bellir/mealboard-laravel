@props(['cards', 'plan', 'rules', 'mealTimes' => []])
@php
    // Every meal the person may book is listed under each day (one per day unless their plan allows several).
    $shown = $plan['meals'];
@endphp
@if ($shown === [])
  <section aria-label="This week bookings" class="rounded-card bg-page p-6 text-[15px] text-muted-light">
    {{ t('No meals to book right now.') }}
  </section>
@else
  <section aria-label="{{ t('This week bookings') }}">
    <ul class="flex flex-col gap-5">
      @foreach ($cards as $card)
        @php
          $date = $card['date'];
          $status = $card['status'];
          $open = $status === 'open';
          $line1 = $date->translatedFormat('l') . ' ' . $date->day . ' ' . $date->translatedFormat('M');
          $hasBooking = $card['booked'] !== [];
          $hint = !$open ? ($status === 'past' ? t('Past day') : t('Locked · deadline passed')) : ($card['outOfAccess'] ? t('Booking paused (no-shows)') : $card['hint']);
        @endphp
        {{-- One block per day: the date once, then a row for each meal, with space between the days. --}}
        <li aria-label="{{ $line1 }}"
            class="flex flex-col gap-4 rounded-card p-5 {{ $open && $hasBooking ? 'bg-booked' : '' }} {{ $open && !$hasBooking ? 'bg-page' : '' }} {{ !$open ? 'bg-cream-deep/70 text-muted-light' : '' }}">
          <header class="flex items-start justify-between gap-3">
            <h3 class="text-xl font-medium tracking-[-0.01em]">
              {{ $line1 }}
              @if ($card['today'])<span class="text-[13px] font-medium text-muted-light"> · {{ t('Today') }}</span>@endif
            </h3>
            @if ($hasBooking)
              <span class="shrink-0 rounded-full px-3 py-1 text-[13px] font-medium {{ $open ? 'bg-booked-ink text-page' : 'bg-booked text-booked-ink' }}">{{ t('Booked') }}</span>
            @endif
          </header>

          <ul class="flex flex-col gap-3">
            @foreach ($shown as $meal)
              @php
                $dish = $card['menu'][$meal] ?? null;
                $booked = in_array($meal, $card['booked'], true);
                $label = $rules->mealLabel($meal);
                $interactive = $open && ($booked || ($dish && !$card['outOfAccess'] && !$card['full']));
                $dishName = $dish ? $dish['name'] : t('{meal} not served', ['meal' => $label]);
                $description = $dish && trim($dish['description']) !== $dish['name'] ? trim($dish['description']) : '';
                $lateCancel = $booked && $status === 'locked' && $rules->lateCancelCounts && !$card['seat']['on'];
              @endphp
              <li class="flex flex-col gap-2 {{ !$loop->first ? 'border-t border-ink/10 pt-3' : '' }}">
                <p dir="auto" class="text-[15px] text-start {{ $dish ? 'text-ink' : 'text-muted-light' }}">
                  @if (count($shown) > 1)<span class="font-medium">{{ $label }} · </span>@endif{{ $dishName }}
                </p>
                @if ($description !== '')
                  <p dir="auto" class="text-start text-[13px] leading-snug text-muted-light">{{ $description }}</p>
                @endif

                <div class="flex flex-wrap items-center gap-3">
                  @if ($interactive)
                    <label class="group flex h-11 cursor-pointer items-center gap-2 rounded-full px-5 text-[14px] font-medium transition-transform duration-200 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ink
                        {{ $booked ? 'bg-booked-ink text-page has-[:checked]:bg-danger-soft has-[:checked]:text-danger has-[:checked]:line-through' : 'bg-ink text-page hover:scale-[1.02] has-[:checked]:bg-lime has-[:checked]:text-ink has-[:checked]:ring-2 has-[:checked]:ring-ink' }}">
                      <input type="checkbox" form="week-form" class="sr-only" name="sel[{{ $card['key'] }}][{{ $meal }}]" value="{{ $booked ? 'cancel' : 'book' }}">
                      <span aria-hidden="true" class="flex size-5 items-center justify-center rounded-full border {{ $booked ? 'border-page bg-page text-booked-ink' : 'border-current' }}">
                        @if ($booked)<x-lucide-check class="size-3.5" />@endif
                      </span>
                      <span class="group-has-[:checked]:hidden">{{ $booked ? t('{meal} booked', ['meal' => $label]) : t('Book {meal}', ['meal' => mb_strtolower($label)]) }}</span>
                      <span class="hidden group-has-[:checked]:inline">{{ $booked ? t('{meal} to cancel', ['meal' => $label]) : t('{meal} selected', ['meal' => $label]) }}</span>
                    </label>
                  @else
                    <span aria-disabled="true" class="flex h-11 cursor-not-allowed items-center gap-2 rounded-full px-5 text-[14px] font-medium {{ $booked ? 'bg-booked-ink text-page' : 'bg-cream text-muted-light/70' }}">
                      <span aria-hidden="true" class="flex size-5 items-center justify-center rounded-full border {{ $booked ? 'border-page bg-page text-booked-ink' : 'border-current' }}">
                        @if ($booked)<x-lucide-check class="size-3.5" />@endif
                      </span>
                      {{ $booked ? t('{meal} booked', ['meal' => $label]) : t('Book {meal}', ['meal' => mb_strtolower($label)]) }}
                    </span>
                  @endif

                  @if ($booked && isset($mealTimes[$meal]))
                    <span class="text-[13px] font-medium text-ink tabular-nums">{{ t('Your time') }} {{ $mealTimes[$meal] }}</span>
                  @endif

                  @if ($lateCancel)
                    <a href="/week/cancel/{{ $card['key'] }}?meals={{ $meal }}" class="flex h-9 items-center rounded-full bg-danger-soft px-4 text-[13px] font-medium text-danger">{{ t('Cancel late · counts as a no-show') }}</a>
                  @endif
                </div>
              </li>
            @endforeach
          </ul>

          <p class="flex items-center gap-2 text-[13px] text-muted-light">
            @if ($open && !$card['outOfAccess'])
              <x-lucide-clock class="size-3.5" aria-hidden="true" />
            @else
              <x-lucide-lock class="size-3.5" aria-hidden="true" />
            @endif
            {{ $hint }}
          </p>
        </li>
      @endforeach
    </ul>
  </section>
@endif
