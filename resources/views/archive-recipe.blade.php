{{--
  Recipes archive (the "recipe" post type archive, /recipes/).
  Every recipe is printed; the tag chips and search filter them in the browser
  (resources/js/modules/recipes.js). Pinned recipes come from the "Pinned"
  recipe category and always lead the list.
--}}
@extends('layouts.app')

@section('content')
@php
  global $wp_query;

  $archive = \App\recipes_archive_data($wp_query->posts ?? []);
  $cards = $archive['cards'];
  $chips = $archive['chips'];
  $total = count($cards);
@endphp

<div class="recipes-page recipes-page--archive" data-recipes-archive>
  <div class="rc-main">
    <header class="rc-head">
      <a class="btn-primary rc-home" href="{{ home_url('/') }}">Return Home</a>
      <h1 class="rc-heading">Recipes</h1>

      @if ($chips)
        <div class="rc-chips" role="group" aria-label="Filter by tag" data-recipe-chips>
          <button type="button" class="rc-chip rc-chip--on" aria-pressed="true" data-tag="">All</button>
          @foreach ($chips as $chip)
            <button type="button" class="rc-chip" aria-pressed="false" data-tag="{{ $chip['slug'] }}">{{ $chip['name'] }}</button>
          @endforeach
        </div>
      @endif

      @if ($total)
        <div class="rc-search-wrap">
          <label for="recipe-search" class="sr-only">Search recipes</label>
          <input id="recipe-search" class="rc-search" type="search" placeholder="Search recipes" autocomplete="off" data-recipe-search>
        </div>
      @endif

      <p class="rc-count" aria-live="polite" data-recipe-count>{{ $total }} {{ $total === 1 ? 'recipe' : 'recipes' }}</p>

      @include('partials.recipe-chef-bot', ['class' => 'rc-bot'])
    </header>

    @if ($total)
      <ul class="rc-list" aria-label="Recipes" data-recipe-list>
        @foreach ($cards as $card)
          <li class="rc-item" data-tags="{{ implode(' ', array_column($card['tags'], 'slug')) }}" data-search="{{ $card['search'] }}">
            <a class="rc-card{{ $card['pinned'] ? ' rc-card--pinned' : '' }}" href="{{ $card['url'] }}">
              <div class="rc-frame">
                <div class="rc-photo rc-tone-{{ $card['tone'] }}{{ ! $card['has_photo'] && $card['icon'] ? ' rc-photo--icon' : '' }}">
                  @if ($card['has_photo'])
                    {!! get_the_post_thumbnail($card['id'], 'medium_large', [
                      'class' => 'rc-img',
                      'alt' => '',
                      'loading' => $loop->index < 4 ? 'eager' : 'lazy',
                      'sizes' => '(max-width: 767px) 84px, (max-width: 1200px) 33vw, 280px',
                    ]) !!}
                  @elseif ($card['icon'])
                    {!! \App\recipe_icon_html($card['icon'], 'rc-icon') !!}
                  @endif
                </div>
              </div>
              <div class="rc-body">
                @if ($card['tags'])
                  <span class="rc-tags">
                    @foreach ($card['tags'] as $tag)
                      <span class="rc-tag">{{ $tag['name'] }}</span>
                    @endforeach
                  </span>
                @endif
                <h2 class="rc-title">{{ $card['title'] }}</h2>
                @if ($card['summary'] !== '')
                  <p class="rc-meta">{{ $card['summary'] }}</p>
                @endif
                @if ($card['pinned'])
                  <span class="sr-only">Pinned</span>
                @endif
              </div>
            </a>
            @if ($card['pinned'])
              <span class="rc-pin" title="Pinned" aria-hidden="true">
                <svg viewBox="0 0 16 16" width="16" height="16" shape-rendering="crispEdges" focusable="false"><rect x="5" y="1" width="6" height="2" fill="currentColor"/><rect x="6" y="3" width="4" height="5" fill="currentColor"/><rect x="3" y="8" width="10" height="2" fill="currentColor"/><rect x="7" y="10" width="2" height="5" fill="currentColor"/></svg>
              </span>
            @endif
          </li>
        @endforeach
      </ul>
      <p class="rc-empty" hidden data-recipe-empty>Sorry, no recipes match that yet.</p>
    @else
      <p class="rc-empty">No recipes yet. Check back soon.</p>
    @endif
  </div>

  <div class="rc-floor" aria-hidden="true"></div>
</div>
@endsection
