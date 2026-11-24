@props([
    'user' => null,
    'items' => [],
    'current' => null,
])

<header {{ $attributes->merge(['class' => 'eb-header']) }}>
    <div class="eb-header-left">
        @if(isset($logo))
            <div class="eb-header-logo">{{ $logo }}</div>
        @endif
        @if(isset($breadcrumb))
            <nav class="eb-header-breadcrumb" aria-label="Breadcrumb">
                {{ $breadcrumb }}
            </nav>
        @endif
    </div>
    
    <div class="eb-header-center">
        @if(isset($search))
            <div class="eb-header-search">{{ $search }}</div>
        @endif
    </div>
    
    <div class="eb-header-right">
        @if(isset($actions))
            <div class="eb-header-actions">{{ $actions }}</div>
        @endif
        @if($user)
            <div class="eb-header-user">
                <x-avatar :name="$user['name']" :src="$user['avatar'] ?? null" size="sm" />
                <div class="eb-header-user-info">
                    <span class="eb-header-user-name">{{ $user['name'] }}</span>
                    <span class="eb-header-user-role">{{ $user['role'] ?? '' }}</span>
                </div>
            </div>
        @endif
    </div>
</header>
