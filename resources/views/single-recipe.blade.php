{{--
  Single recipe. On desktop the ingredients and method sit side by side; on
  phones they become two tabs (resources/js/modules/recipes.js). Ingredient
  amounts in .rd-qty are rescaled by the servings control. The Photos section
  links each picture to its full image; the script opens them in a viewer.
--}}
@extends('layouts.app')

@section('content')
@while(have_posts())
@php
  // the_post() lives in this block on purpose: Blade swallows an inline php
  // directive that is followed by a block one, and the loop would never advance.
  the_post();

  $recipe = \App\recipe_data(get_post());
  $archiveUrl = \App\recipe_archive_url();
  $hasIngredients = $recipe['ingredient_count'] > 0;
  $hasSteps = $recipe['step_count'] > 0;
  $hasTabs = $hasIngredients && $hasSteps;
  $stepNumber = 0;
@endphp

<article
  class="recipes-page recipes-page--single{{ $hasTabs ? ' rd-has-tabs' : '' }}"
  data-recipe
  data-servings="{{ $recipe['servings'] }}"
>
  <div class="rd-main">
    <div class="rd-top rd-noprint">
      <a class="btn-primary rd-back" href="{{ $archiveUrl }}">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M15 18l-6-6 6-6"/></svg>
        All Recipes
      </a>
      {{-- Home Screen app only; kept on the device (see recipes.js). --}}
      <button type="button" class="rd-fav" aria-pressed="false" data-recipe-fav="{{ $recipe['id'] }}">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1-1.1a5.5 5.5 0 0 0-7.8 7.8l1 1.1L12 21.3l7.8-7.8 1-1.1a5.5 5.5 0 0 0 0-7.8z"/></svg>
        Favorite
      </button>
      <div class="rd-top-actions">
        @if ($hasTabs)
          <a class="rd-ghost" href="#method">Jump to Method</a>
        @endif
        <button type="button" class="rd-ghost" data-recipe-print>Print</button>
      </div>
    </div>

    <section class="rd-hero{{ $recipe['has_photo'] ? '' : ($recipe['icon'] ? ' rd-hero--icon' : ' rd-hero--no-photo') }}">
      <div class="rd-frame">
        <div class="rd-photo rc-tone-{{ $recipe['tone'] }}{{ ! $recipe['has_photo'] && $recipe['icon'] ? ' rc-photo--icon' : '' }}">
          @if ($recipe['has_photo'])
            {!! get_the_post_thumbnail($recipe['id'], 'large', [
              'class' => 'rd-img',
              'alt' => $recipe['title'],
              'loading' => 'eager',
              'fetchpriority' => 'high',
              'sizes' => '(max-width: 767px) 100vw, (max-width: 1228px) 50vw, 546px',
            ]) !!}
          @elseif ($recipe['icon'])
            {!! \App\recipe_icon_html($recipe['icon'], 'rd-icon') !!}
          @else
            @include('partials.recipe-chef-bot', ['class' => 'rd-bot'])
          @endif
        </div>
      </div>

      <div class="rd-hero-text">
        @if ($recipe['tags'])
          <p class="rd-kicker">
            @foreach ($recipe['tags'] as $tag)
              <a href="{{ \App\recipe_tag_url($tag['slug']) }}">{{ $tag['name'] }}</a>@unless ($loop->last) <span aria-hidden="true">•</span> @endunless
            @endforeach
          </p>
        @endif

        <h1 class="rd-title">{{ $recipe['title'] }}</h1>

        @if ($recipe['intro'] !== '')
          <p class="rd-intro">{{ $recipe['intro'] }}</p>
        @endif

        @if ($recipe['stats'])
          <dl class="rd-stats">
            @foreach ($recipe['stats'] as $stat)
              <div>
                <dt>{{ $stat['label'] }}</dt>
                <dd>{{ $stat['value'] }}@if ($stat['detail'] !== '') <small>{{ $stat['detail'] }}</small>@endif</dd>
              </div>
            @endforeach
          </dl>
        @endif
      </div>
    </section>

    @if ($hasTabs)
      <div class="rd-tabs-sentinel" aria-hidden="true" data-recipe-tabs-sentinel></div>
      <div class="rd-tabs rd-noprint" role="tablist" aria-label="Recipe sections" data-recipe-tabs>
        <button type="button" role="tab" id="tab-ing" aria-controls="panel-ing" aria-selected="true" class="rd-tab">Ingredients <span class="rd-badge" data-got-badge>0/{{ $recipe['ingredient_count'] }}</span></button>
        <button type="button" role="tab" id="tab-method" aria-controls="panel-method" aria-selected="false" tabindex="-1" class="rd-tab">Method <span class="rd-badge" data-done-badge>0/{{ $recipe['step_count'] }}</span></button>
      </div>
    @endif

    @if ($hasIngredients || $hasSteps || $recipe['notes'])
      <section class="rd-cols">
        @if ($hasIngredients)
          <div class="rd-ing-card rd-panel" id="panel-ing" @if ($hasTabs) role="tabpanel" aria-labelledby="tab-ing" @endif>
            <div class="rd-ing-head">
              <h2 class="rd-h2 rd-panel-title">Ingredients</h2>
              @if ($recipe['scalable'])
                <div class="rd-servings rd-noprint" role="group" aria-label="{{ $recipe['servings'] ? 'Servings' : 'Recipe scale' }}" data-recipe-scale hidden>
                  <button type="button" class="rd-step-btn" data-scale="less" aria-label="{{ $recipe['servings'] ? 'Fewer servings' : 'Smaller batch' }}">−</button>
                  <span class="rd-servings-label" aria-live="polite">{{ $recipe['servings'] ? 'Serves' : 'Scale' }} <strong data-scale-value>{{ $recipe['servings'] ?: '1×' }}</strong></span>
                  <button type="button" class="rd-step-btn" data-scale="more" aria-label="{{ $recipe['servings'] ? 'More servings' : 'Larger batch' }}">+</button>
                </div>
              @endif
            </div>

            @foreach ($recipe['ingredients'] as $group)
              @if ($group['heading'] !== '')
                <h3 class="rd-group">{{ $group['heading'] }}</h3>
              @endif
              @if ($group['items'])
                <ul class="rd-ing-list">
                  @foreach ($group['items'] as $item)
                    <li>
                      <label class="rd-ing">
                        <input type="checkbox" data-ing>
                        <span class="rd-ing-text">{!! $item !!}</span>
                      </label>
                    </li>
                  @endforeach
                </ul>
              @endif
            @endforeach

            <p class="rd-hint rd-noprint">Tap an ingredient to check it off.</p>
          </div>
        @endif

        @if ($hasSteps || $recipe['notes'])
          <div class="rd-method" id="method">
            @if ($hasSteps)
              <div class="rd-panel rd-method-panel" id="panel-method" @if ($hasTabs) role="tabpanel" aria-labelledby="tab-method" @endif>
                <div class="rd-method-head rd-panel-title">
                  <h2 class="rd-h2">Method</h2>
                  <span class="rd-progress rd-noprint" data-progress aria-live="polite"></span>
                </div>

                @foreach ($recipe['steps'] as $group)
                  @if ($group['heading'] !== '')
                    <h3 class="rd-group">{{ $group['heading'] }}</h3>
                  @endif
                  @if ($group['items'])
                    <ol class="rd-steps" start="{{ $stepNumber + 1 }}">
                      @foreach ($group['items'] as $step)
                        @php $stepNumber++; @endphp
                        <li>
                          <button type="button" class="rd-step" aria-pressed="false" data-step>
                            <span class="rd-num">{{ $stepNumber }}</span>
                            <span class="rd-step-text">{{ $step }}</span>
                          </button>
                        </li>
                      @endforeach
                    </ol>
                  @endif
                @endforeach
              </div>
            @endif

            @if ($recipe['notes'])
              <aside class="rd-notes">
                <div class="rd-notes-bot" aria-hidden="true">
                  <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="56" height="56" shape-rendering="crispEdges" focusable="false"><rect x="6" y="14" width="2" height="2" fill="#6b7280"/><rect x="8" y="14" width="2" height="2" fill="#6b7280"/><rect x="7" y="9" width="2" height="1" fill="#9ca3af"/><rect x="7" y="0" width="2" height="2" fill="#6b7280"/><rect x="7" y="0" width="2" height="1" fill="#ef4444"/><rect x="3" y="3" width="10" height="6" fill="#9ca3af"/><rect x="4" y="4" width="8" height="4" fill="#d1d5db"/><rect x="5" y="5" width="2" height="2" fill="#60a5fa"/><rect x="9" y="5" width="2" height="2" fill="#60a5fa"/><rect x="2" y="5" width="1" height="2" fill="#9ca3af"/><rect x="13" y="5" width="1" height="2" fill="#9ca3af"/><rect x="4" y="10" width="8" height="4" fill="#9ca3af"/><rect x="5" y="11" width="6" height="2" fill="#d1d5db"/><rect x="3" y="11" width="1" height="2" fill="#9ca3af"/><rect x="12" y="11" width="1" height="2" fill="#9ca3af"/><rect x="13" y="10" width="1" height="1" fill="#9ca3af"/></svg>
                </div>
                <div>
                  <h3 class="rd-notes-title">Luke's Notes</h3>
                  <ul>
                    @foreach ($recipe['notes'] as $note)
                      <li>{{ $note }}</li>
                    @endforeach
                  </ul>
                </div>
              </aside>
            @endif
          </div>
        @endif
      </section>
    @endif

    @if ($recipe['photos'])
      <section class="rd-photos rd-noprint" data-recipe-photos>
        <div class="rd-photos-head">
          <h2 class="rd-h2">Photos</h2>
          <span class="rd-photos-count">{{ count($recipe['photos']) }} {{ count($recipe['photos']) === 1 ? 'photo' : 'photos' }}</span>
        </div>
        <ul class="rd-photo-grid">
          @foreach ($recipe['photos'] as $photo)
            <li>
              <a href="{{ $photo['url'] }}" data-photo data-srcset="{{ $photo['srcset'] }}" data-width="{{ $photo['width'] }}" data-height="{{ $photo['height'] }}">
                {!! wp_get_attachment_image($photo['id'], 'medium_large', false, [
                  'class' => 'rd-img',
                  'alt' => $photo['alt'],
                  'loading' => 'lazy',
                  'sizes' => '(max-width: 767px) 150px, 220px',
                ]) !!}
              </a>
            </li>
          @endforeach
        </ul>
      </section>
    @endif

    @if ($recipe['related'])
      <section class="rd-related rd-noprint">
        <h2 class="rd-h2">More {{ $recipe['section']['name'] }}</h2>
        <div class="rd-more">
          @foreach ($recipe['related'] as $card)
            <a href="{{ $card['url'] }}">
              <span class="rd-thumb rc-tone-{{ $card['tone'] }}{{ ! $card['has_photo'] && $card['icon'] ? ' rc-photo--icon' : '' }}" aria-hidden="true">
                @if ($card['has_photo'])
                  {!! get_the_post_thumbnail($card['id'], 'medium', ['class' => 'rd-img', 'alt' => '', 'loading' => 'lazy', 'sizes' => '150px']) !!}
                @elseif ($card['icon'])
                  {!! \App\recipe_icon_html($card['icon'], 'rd-thumb-icon') !!}
                @endif
              </span>
              <span class="rd-more-text">
                <strong>{{ $card['title'] }}</strong>
                @if ($card['summary'] !== '')
                  <small>{{ $card['summary'] }}</small>
                @endif
              </span>
            </a>
          @endforeach
        </div>
      </section>
    @endif
  </div>

  <div class="rc-floor rd-noprint" aria-hidden="true"></div>
</article>
@endwhile
@endsection
