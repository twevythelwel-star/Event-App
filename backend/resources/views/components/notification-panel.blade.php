@props([
    'title',
    'items' => [],
    'empty' => false,
    'emptyTitle' => 'No notifications',
    'emptyDescription' => 'You\'re all caught up!',
])

<div {{ $attributes->merge(['class' => 'eb-notification-panel']) }}>
    <div class="eb-notification-header">
        <h3 class="eb-notification-title"><img src="{{ asset('images/branding/logos/eventbite-logo-mark-32.png') }}" alt="" class="eb-notification-brand" width="18" height="18" loading="lazy" decoding="async">{{ $title ?? 'Notifications' }}</h3>
        @if(!empty($items))
            <button type="button" class="eb-notification-mark-all">Mark all as read</button>
        @endif
    </div>
    
    <div class="eb-notification-list">
        @if($empty || empty($items))
            <x-empty-state :title="$emptyTitle" :description="$emptyDescription" icon="bell" />
        @else
            @foreach($items as $item)
                <div class="eb-notification-item {{ isset($item['unread']) && $item['unread'] ? 'eb-notification-unread' : '' }}">
                    <div class="eb-notification-icon">
                        <x-icon :name="$item['icon'] ?? 'bell'" size="md" />
                    </div>
                    <div class="eb-notification-content">
                        <div class="eb-notification-message">{{ $item['message'] }}</div>
                        <div class="eb-notification-time">{{ $item['time'] }}</div>
                    </div>
                    @if(isset($item['unread']) && $item['unread'])
                        <span class="eb-notification-dot" aria-label="Unread"></span>
                    @endif
                </div>
            @endforeach
        @endif
    </div>
    
    @if(!empty($items))
        <div class="eb-notification-footer">
            <a href="{{ route('notifications.index') }}" class="eb-notification-view-all">View all notifications</a>
        </div>
    @endif
</div>
