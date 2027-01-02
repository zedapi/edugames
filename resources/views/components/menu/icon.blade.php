@props(['name'])

@switch($name)
    @case('home')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path fill-rule="evenodd" clip-rule="evenodd" d="M11.4697 3.46967C11.7626 3.17678 12.2374 3.17678 12.5303 3.46967L20.0303 10.9697C20.3232 11.2626 20.3232 11.7374 20.0303 12.0303C19.7374 12.3232 19.2626 12.3232 18.9697 12.0303L18.75 11.8107V19C18.75 20.2426 17.7426 21.25 16.5 21.25H14C13.5858 21.25 13.25 20.9142 13.25 20.5V16C13.25 15.5858 12.9142 15.25 12.5 15.25H11.5C11.0858 15.25 10.75 15.5858 10.75 16V20.5C10.75 20.9142 10.4142 21.25 10 21.25H7.5C6.25736 21.25 5.25 20.2426 5.25 19V11.8107L5.03033 12.0303C4.73744 12.3232 4.26256 12.3232 3.96967 12.0303C3.67678 11.7374 3.67678 11.2626 3.96967 10.9697L11.4697 3.46967ZM6.75 10.3107V19C6.75 19.4142 7.08579 19.75 7.5 19.75H9.25V16C9.25 14.7574 10.2574 13.75 11.5 13.75H12.5C13.7426 13.75 14.75 14.7574 14.75 16V19.75H16.5C16.9142 19.75 17.25 19.4142 17.25 19V10.3107L12 5.06066L6.75 10.3107Z" fill="currentColor"></path>
        </svg>
        @break

    @case('home-solid')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path fill-rule="evenodd" clip-rule="evenodd" d="M11.4697 3.46967C11.7626 3.17678 12.2374 3.17678 12.5303 3.46967L20.0303 10.9697C20.3232 11.2626 20.3232 11.7374 20.0303 12.0303C19.7374 12.3232 19.2626 12.3232 18.9697 12.0303L18.75 11.8107V19C18.75 20.2426 17.7426 21.25 16.5 21.25H14C13.5858 21.25 13.25 20.9142 13.25 20.5V16C13.25 15.5858 12.9142 15.25 12.5 15.25H11.5C11.0858 15.25 10.75 15.5858 10.75 16V20.5C10.75 20.9142 10.4142 21.25 10 21.25H7.5C6.25736 21.25 5.25 20.2426 5.25 19V11.8107L5.03033 12.0303C4.73744 12.3232 4.26256 12.3232 3.96967 12.0303C3.67678 11.7374 3.67678 11.2626 3.96967 10.9697L11.4697 3.46967Z" fill="currentColor"></path>
        </svg>
        @break

    @case('dashboard')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path fill-rule="evenodd" clip-rule="evenodd" d="M5.5 3.25C4.25736 3.25 3.25 4.25736 3.25 5.5V8.99998C3.25 10.2426 4.25736 11.25 5.5 11.25H9C10.2426 11.25 11.25 10.2426 11.25 8.99998V5.5C11.25 4.25736 10.2426 3.25 9 3.25H5.5ZM4.75 5.5C4.75 5.08579 5.08579 4.75 5.5 4.75H9C9.41421 4.75 9.75 5.08579 9.75 5.5V8.99998C9.75 9.41419 9.41421 9.74998 9 9.74998H5.5C5.08579 9.74998 4.75 9.41419 4.75 8.99998V5.5ZM5.5 12.75C4.25736 12.75 3.25 13.7574 3.25 15V18.5C3.25 19.7426 4.25736 20.75 5.5 20.75H9C10.2426 20.75 11.25 19.7427 11.25 18.5V15C11.25 13.7574 10.2426 12.75 9 12.75H5.5ZM4.75 15C4.75 14.5858 5.08579 14.25 5.5 14.25H9C9.41421 14.25 9.75 14.5858 9.75 15V18.5C9.75 18.9142 9.41421 19.25 9 19.25H5.5C5.08579 19.25 4.75 18.9142 4.75 18.5V15ZM12.75 5.5C12.75 4.25736 13.7574 3.25 15 3.25H18.5C19.7426 3.25 20.75 4.25736 20.75 5.5V8.99998C20.75 10.2426 19.7426 11.25 18.5 11.25H15C13.7574 11.25 12.75 10.2426 12.75 8.99998V5.5ZM15 4.75C14.5858 4.75 14.25 5.08579 14.25 5.5V8.99998C14.25 9.41419 14.5858 9.74998 15 9.74998H18.5C18.9142 9.74998 19.25 9.41419 19.25 8.99998V5.5C19.25 5.08579 18.9142 4.75 18.5 4.75H15ZM15 12.75C13.7574 12.75 12.75 13.7574 12.75 15V18.5C12.75 19.7426 13.7574 20.75 15 20.75H18.5C19.7426 20.75 20.75 19.7427 20.75 18.5V15C20.75 13.7574 19.7426 12.75 18.5 12.75H15ZM14.25 15C14.25 14.5858 14.5858 14.25 15 14.25H18.5C18.9142 14.25 19.25 14.5858 19.25 15V18.5C19.25 18.9142 18.9142 19.25 18.5 19.25H15C14.5858 19.25 14.25 18.9142 14.25 18.5V15Z" fill="currentColor"></path>
        </svg>
        @break

    @case('user-profile')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path fill-rule="evenodd" clip-rule="evenodd" d="M12 3.5C7.30558 3.5 3.5 7.30558 3.5 12C3.5 14.1526 4.3002 16.1184 5.61936 17.616C6.17279 15.3096 8.24852 13.5955 10.7246 13.5955H13.2746C15.7509 13.5955 17.8268 15.31 18.38 17.6167C19.6996 16.119 20.5 14.153 20.5 12C20.5 7.30558 16.6944 3.5 12 3.5ZM17.0246 18.8566V18.8455C17.0246 16.7744 15.3457 15.0955 13.2746 15.0955H10.7246C8.65354 15.0955 6.97461 16.7744 6.97461 18.8455V18.856C8.38223 19.8895 10.1198 20.5 12 20.5C13.8798 20.5 15.6171 19.8898 17.0246 18.8566ZM2 12C2 6.47715 6.47715 2 12 2C17.5228 2 22 6.47715 22 12C22 17.5228 17.5228 22 12 22C6.47715 22 2 17.5228 2 12ZM11.9991 7.25C10.8847 7.25 9.98126 8.15342 9.98126 9.26784C9.98126 10.3823 10.8847 11.2857 11.9991 11.2857C13.1135 11.2857 14.0169 10.3823 14.0169 9.26784C14.0169 8.15342 13.1135 7.25 11.9991 7.25ZM8.48126 9.26784C8.48126 7.32499 10.0563 5.75 11.9991 5.75C13.9419 5.75 15.5169 7.32499 15.5169 9.26784C15.5169 11.2107 13.9419 12.7857 11.9991 12.7857C10.0563 12.7857 8.48126 11.2107 8.48126 9.26784Z" fill="currentColor"></path>
        </svg>
        @break

    @case('authentication')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path fill-rule="evenodd" clip-rule="evenodd" d="M14 2.75C14 2.33579 14.3358 2 14.75 2C15.1642 2 15.5 2.33579 15.5 2.75V5.73291L17.75 5.73291H19C19.4142 5.73291 19.75 6.0687 19.75 6.48291C19.75 6.89712 19.4142 7.23291 19 7.23291H18.5L18.5 12.2329C18.5 15.5691 15.9866 18.3183 12.75 18.6901V21.25C12.75 21.6642 12.4142 22 12 22C11.5858 22 11.25 21.6642 11.25 21.25V18.6901C8.01342 18.3183 5.5 15.5691 5.5 12.2329L5.5 7.23291H5C4.58579 7.23291 4.25 6.89712 4.25 6.48291C4.25 6.0687 4.58579 5.73291 5 5.73291L6.25 5.73291L8.5 5.73291L8.5 2.75C8.5 2.33579 8.83579 2 9.25 2C9.66421 2 10 2.33579 10 2.75L10 5.73291L14 5.73291V2.75ZM7 7.23291L7 12.2329C7 14.9943 9.23858 17.2329 12 17.2329C14.7614 17.2329 17 14.9943 17 12.2329L17 7.23291L7 7.23291Z" fill="currentColor"></path>
        </svg>
        @break

    @case('device-mobile')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="7" y="2" width="10" height="20" rx="2" stroke="currentColor" stroke-width="1.8"></rect>
            <path d="M11 18H13" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
        </svg>
        @break

    @case('device-tablet')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="5" y="2" width="14" height="20" rx="2" stroke="currentColor" stroke-width="1.8"></rect>
            <path d="M11 18H13" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
        </svg>
        @break

    @case('device-desktop')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="3" y="4" width="18" height="12" rx="2" stroke="currentColor" stroke-width="1.8"></rect>
            <path d="M8 20H16" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M12 16V20" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
        </svg>
        @break

    @case('location-pin')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 21S6 16.65 6 11A6 6 0 1 1 18 11C18 16.65 12 21 12 21Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"></path>
            <circle cx="12" cy="11" r="2" stroke="currentColor" stroke-width="1.8"></circle>
        </svg>
        @break

    @case('notification')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path fill-rule="evenodd" clip-rule="evenodd" d="M12 3.25C8.82436 3.25 6.25 5.82436 6.25 9V11.0817C6.25 12.2427 5.84346 13.3669 5.10111 14.2588L3.50308 16.1785C2.69008 17.1552 3.38455 18.75 4.65525 18.75H19.3448C20.6155 18.75 21.3099 17.1552 20.4969 16.1785L18.8989 14.2588C18.1565 13.3669 17.75 12.2427 17.75 11.0817V9C17.75 5.82436 15.1756 3.25 12 3.25ZM7.75 9C7.75 6.65279 9.65279 4.75 12 4.75C14.3472 4.75 16.25 6.65279 16.25 9V11.0817C16.25 12.5909 16.7784 14.0523 17.7451 15.2135L19.3431 17.1333C19.3973 17.1983 19.3509 17.25 19.3448 17.25H4.65525C4.64906 17.25 4.60269 17.1983 4.65685 17.1333L6.25488 15.2135C7.22165 14.0523 7.75 12.5909 7.75 11.0817V9ZM9.25 20C9.25 19.5858 9.58579 19.25 10 19.25H14C14.4142 19.25 14.75 19.5858 14.75 20C14.75 21.5188 13.5188 22.75 12 22.75C10.4812 22.75 9.25 21.5188 9.25 20ZM10.8721 20.75C11.1326 21.197 11.6178 21.5 12 21.5C12.3822 21.5 12.8674 21.197 13.1279 20.75H10.8721Z" fill="currentColor"></path>
        </svg>
        @break

    @case('article')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path fill-rule="evenodd" clip-rule="evenodd" d="M6 3.25C4.48122 3.25 3.25 4.48122 3.25 6V18C3.25 19.5188 4.48122 20.75 6 20.75H18C19.5188 20.75 20.75 19.5188 20.75 18V6C20.75 4.48122 19.5188 3.25 18 3.25H6ZM4.75 6C4.75 5.30964 5.30964 4.75 6 4.75H18C18.6904 4.75 19.25 5.30964 19.25 6V18C19.25 18.6904 18.6904 19.25 18 19.25H6C5.30964 19.25 4.75 18.6904 4.75 18V6ZM7.25 8C7.25 7.58579 7.58579 7.25 8 7.25H16C16.4142 7.25 16.75 7.58579 16.75 8C16.75 8.41421 16.4142 8.75 16 8.75H8C7.58579 8.75 7.25 8.41421 7.25 8ZM7.25 12C7.25 11.5858 7.58579 11.25 8 11.25H16C16.4142 11.25 16.75 11.5858 16.75 12C16.75 12.4142 16.4142 12.75 16 12.75H8C7.58579 12.75 7.25 12.4142 7.25 12ZM8 15.25C7.58579 15.25 7.25 15.5858 7.25 16C7.25 16.4142 7.58579 16.75 8 16.75H13C13.4142 16.75 13.75 16.4142 13.75 16C13.75 15.5858 13.4142 15.25 13 15.25H8Z" fill="currentColor"></path>
        </svg>
        @break

    @case('clock')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path fill-rule="evenodd" clip-rule="evenodd" d="M12 3.25C7.16751 3.25 3.25 7.16751 3.25 12C3.25 16.8325 7.16751 20.75 12 20.75C16.8325 20.75 20.75 16.8325 20.75 12C20.75 7.16751 16.8325 3.25 12 3.25ZM4.75 12C4.75 7.99694 7.99694 4.75 12 4.75C16.0031 4.75 19.25 7.99694 19.25 12C19.25 16.0031 16.0031 19.25 12 19.25C7.99694 19.25 4.75 16.0031 4.75 12ZM12 6.75C12.4142 6.75 12.75 7.08579 12.75 7.5V11.567L15.1657 13.1775C15.5103 13.4072 15.6035 13.8728 15.3737 14.2174C15.144 14.562 14.6784 14.6552 14.3338 14.4254L11.584 12.5922C11.3754 12.4531 11.25 12.219 11.25 11.9683V7.5C11.25 7.08579 11.5858 6.75 12 6.75Z" fill="currentColor"></path>
        </svg>
        @break

    @case('calendar')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M7.75 3.75V6.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M16.25 3.75V6.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M4.75 9.25H19.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M6.5 5.25H17.5C18.6046 5.25 19.5 6.14543 19.5 7.25V18C19.5 19.1046 18.6046 20 17.5 20H6.5C5.39543 20 4.5 19.1046 4.5 18V7.25C4.5 6.14543 5.39543 5.25 6.5 5.25Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('eye')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M3.75 12C5.45 8.8 8.23 6.75 12 6.75C15.77 6.75 18.55 8.8 20.25 12C18.55 15.2 15.77 17.25 12 17.25C8.23 17.25 5.45 15.2 3.75 12Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M12 14.25C13.2426 14.25 14.25 13.2426 14.25 12C14.25 10.7574 13.2426 9.75 12 9.75C10.7574 9.75 9.75 10.7574 9.75 12C9.75 13.2426 10.7574 14.25 12 14.25Z" stroke="currentColor" stroke-width="1.7"></path>
        </svg>
        @break

    @case('eye-off')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M3.75 12C5.45 8.8 8.23 6.75 12 6.75C15.77 6.75 18.55 8.8 20.25 12C18.55 15.2 15.77 17.25 12 17.25C8.23 17.25 5.45 15.2 3.75 12Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M12 14.25C13.2426 14.25 14.25 13.2426 14.25 12C14.25 10.7574 13.2426 9.75 12 9.75C10.7574 9.75 9.75 10.7574 9.75 12C9.75 13.2426 10.7574 14.25 12 14.25Z" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M4.75 19.25L19.25 4.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('chevron-left')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M14.75 6.5L9.25 12L14.75 17.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('chevron-right')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M9.25 6.5L14.75 12L9.25 17.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('chevron-double-left')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M18 6.5L12.5 12L18 17.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M11.5 6.5L6 12L11.5 17.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('chevron-double-right')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M6 6.5L11.5 12L6 17.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M12.5 6.5L18 12L12.5 17.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('plus')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 5.75V18.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M5.75 12H18.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
        </svg>
        @break

    @case('minus')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M5.75 12H18.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
        </svg>
        @break

    @case('math-divide')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M5.75 12H18.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <circle cx="12" cy="7" r="1.2" fill="currentColor"></circle>
            <circle cx="12" cy="17" r="1.2" fill="currentColor"></circle>
        </svg>
        @break

    @case('math-compare')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M10 6.5L4.75 12L10 17.5M14 6.5L19.25 12L14 17.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('upload')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 14.75V4.75" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M7.75 9L12 4.75L16.25 9" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M5.75 14.75V17.25C5.75 18.3546 6.64543 19.25 7.75 19.25H16.25C17.3546 19.25 18.25 18.3546 18.25 17.25V14.75" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('download')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 4.75V14.75" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M16.25 10.5L12 14.75L7.75 10.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M5.75 16.75V19.25C5.75 20.3546 6.64543 21.25 7.75 21.25H16.25C17.3546 21.25 18.25 20.3546 18.25 19.25V16.75" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('edit')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M13.25 5.75L18.25 10.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M4.75 19.25L6.12 14.04L15.54 4.62C16.32 3.84 17.58 3.84 18.36 4.62L19.38 5.64C20.16 6.42 20.16 7.68 19.38 8.46L9.96 17.88L4.75 19.25Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('filter')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M5 7.25H19" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M7.5 12H16.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M10 16.75H14" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('sort')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M8 4.5V19.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M4.75 8L8 4.5L11.25 8" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M16 19.5V4.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M12.75 16L16 19.5L19.25 16" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('refresh')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M18.5 9.5C17.65 6.98 15.28 5.25 12.5 5.25C9.02 5.25 6.25 8.02 6.25 11.5C6.25 14.98 9.02 17.75 12.5 17.75C14.48 17.75 16.23 16.84 17.38 15.43" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M18.75 5.75V9.75H14.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('printer')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M7 8V4.75H17V8" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M7.75 18.75H16.25C17.2165 18.75 18 17.9665 18 17V12.75H6V17C6 17.9665 6.7835 18.75 7.75 18.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M6 15.25H4.75C3.7835 15.25 3 14.4665 3 13.5V10.75C3 9.7835 3.7835 9 4.75 9H19.25C20.2165 9 21 9.7835 21 10.75V13.5C21 14.4665 20.2165 15.25 19.25 15.25H18" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M17 12.25H17.01" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"></path>
        </svg>
        @break

    @case('calculator')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="5" y="3.75" width="14" height="16.5" rx="2.2" stroke="currentColor" stroke-width="1.7"></rect>
            <path d="M8.5 7.75H15.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M8.5 11.75H8.51M12 11.75H12.01M15.5 11.75H15.51M8.5 15.25H8.51M12 15.25H12.01M15.5 15.25H15.51" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"></path>
        </svg>
        @break

    @case('abacus')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="4" y="4.25" width="16" height="15.5" rx="2.2" stroke="currentColor" stroke-width="1.7"></rect>
            <path d="M4 9.75H20" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M9 7H9.01M15 7H15.01M9 13H9.01M9 16.25H9.01M15 13H15.01M15 16.25H15.01" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"></path>
        </svg>
        @break

    @case('clipboard-list')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M9 4.75H15C15 5.99264 13.9926 7 12.75 7H11.25C10.0074 7 9 5.99264 9 4.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M8 5.75H6.75C5.64543 5.75 4.75 6.64543 4.75 7.75V18.25C4.75 19.3546 5.64543 20.25 6.75 20.25H17.25C18.3546 20.25 19.25 19.3546 19.25 18.25V7.75C19.25 6.64543 18.3546 5.75 17.25 5.75H16" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M8.25 11H15.75M8.25 15H13.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('trending-up')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M20 7L13 14L9 10L4 15" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M15 7H20V12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('trash')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M6.75 7.75H17.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M10.25 4.75H13.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M8.25 7.75L8.85 18.35C8.91 19.42 9.8 20.25 10.86 20.25H13.14C14.2 20.25 15.09 19.42 15.15 18.35L15.75 7.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M10.75 11.25V16.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M13.25 11.25V16.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('trash-can')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path fill-rule="evenodd" clip-rule="evenodd" d="M9.5 4.75C9.5 3.7835 10.2835 3 11.25 3H12.75C13.7165 3 14.5 3.7835 14.5 4.75V5.25H18.25C18.6642 5.25 19 5.58579 19 6C19 6.41421 18.6642 6.75 18.25 6.75H5.75C5.33579 6.75 5 6.41421 5 6C5 5.58579 5.33579 5.25 5.75 5.25H9.5V4.75ZM11 5.25H13V4.75C13 4.61193 12.8881 4.5 12.75 4.5H11.25C11.1119 4.5 11 4.61193 11 4.75V5.25ZM7.25 8.25C7.66421 8.25 8 8.58579 8 9V17.75C8 18.7165 8.7835 19.5 9.75 19.5H14.25C15.2165 19.5 16 18.7165 16 17.75V9C16 8.58579 16.3358 8.25 16.75 8.25C17.1642 8.25 17.5 8.58579 17.5 9V17.75C17.5 19.5449 16.0449 21 14.25 21H9.75C7.95507 21 6.5 19.5449 6.5 17.75V9C6.5 8.58579 6.83579 8.25 7.25 8.25ZM10.25 10.25C10.6642 10.25 11 10.5858 11 11V16.5C11 16.9142 10.6642 17.25 10.25 17.25C9.83579 17.25 9.5 16.9142 9.5 16.5V11C9.5 10.5858 9.83579 10.25 10.25 10.25ZM14.5 11C14.5 10.5858 14.1642 10.25 13.75 10.25C13.3358 10.25 13 10.5858 13 11V16.5C13 16.9142 13.3358 17.25 13.75 17.25C14.1642 17.25 14.5 16.9142 14.5 16.5V11Z" fill="currentColor"></path>
        </svg>
        @break

    @case('admin-panel')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path fill-rule="evenodd" clip-rule="evenodd" d="M12 2.75L19.25 5.55882V11.6364C19.25 16.1444 16.2929 20.1274 12 21.25C7.70711 20.1274 4.75 16.1444 4.75 11.6364V5.55882L12 2.75ZM6.25 6.58974V11.6364C6.25 15.1902 8.47344 18.3674 12 19.7128C15.5266 18.3674 17.75 15.1902 17.75 11.6364V6.58974L12 4.3624L6.25 6.58974ZM12 7.75C12.4142 7.75 12.75 8.08579 12.75 8.5V11.1893L14.2803 12.7197C14.5732 13.0126 14.5732 13.4874 14.2803 13.7803C13.9874 14.0732 13.5126 14.0732 13.2197 13.7803L11.4697 12.0303C11.329 11.8897 11.25 11.6989 11.25 11.5V8.5C11.25 8.08579 11.5858 7.75 12 7.75Z" fill="currentColor"></path>
        </svg>
        @break

    @case('arrow-right')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M5 12H18.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M13 6.75L18.25 12L13 17.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('arrow-left')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M19 12H5.75" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M11 6.75L5.75 12L11 17.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('arrow-down')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 5V18.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M6.75 13L12 18.25L17.25 13" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('arrow-up-left')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M17.25 17.25L6.75 6.75" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M13.25 6.75H6.75V13.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('external-link')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M13.75 4.75H19.25V10.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M19.25 4.75L11.5 12.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M17.25 13.75V17.25C17.25 18.3546 16.3546 19.25 15.25 19.25H6.75C5.64543 19.25 4.75 18.3546 4.75 17.25V8.75C4.75 7.64543 5.64543 6.75 6.75 6.75H10.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('book-open')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4.75 5.75C4.75 4.92157 5.42157 4.25 6.25 4.25H9.25C10.7688 4.25 12 5.48122 12 7V19.25C12 18.0074 10.9926 17 9.75 17H6.25C5.42157 17 4.75 16.3284 4.75 15.5V5.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M19.25 5.75C19.25 4.92157 18.5784 4.25 17.75 4.25H14.75C13.2312 4.25 12 5.48122 12 7V19.25C12 18.0074 13.0074 17 14.25 17H17.75C18.5784 17 19.25 16.3284 19.25 15.5V5.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('presentation')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M3.5 4.25H20.5M5.25 4.25V13.75C5.25 14.5784 5.92157 15.25 6.75 15.25H17.25C18.0784 15.25 18.75 14.5784 18.75 13.75V4.25M12 15.25V17.5M8.25 20.25L12 17.5L15.75 20.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M9 11.75V10M12 11.75V7.75M15 11.75V9.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('library')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4.75 5.75C4.75 5.19772 5.19772 4.75 5.75 4.75H7.25C7.80228 4.75 8.25 5.19772 8.25 5.75V18.25C8.25 18.8023 7.80228 19.25 7.25 19.25H5.75C5.19772 19.25 4.75 18.8023 4.75 18.25V5.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M10.75 5.75C10.75 5.19772 11.1977 4.75 11.75 4.75H13.25C13.8023 4.75 14.25 5.19772 14.25 5.75V18.25C14.25 18.8023 13.8023 19.25 13.25 19.25H11.75C11.1977 19.25 10.75 18.8023 10.75 18.25V5.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M16.8 7.2L18.25 6.8C18.78 6.65 19.33 6.97 19.47 7.5L22 17C22.15 17.53 21.83 18.08 21.3 18.22L19.85 18.62" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('bookmark')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M6.75 5.75C6.75 5.19772 7.19772 4.75 7.75 4.75H16.25C16.8023 4.75 17.25 5.19772 17.25 5.75V19.25L12 15.75L6.75 19.25V5.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('game')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M8.25 12.25V15.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M6.5 14H10" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M15.25 13.25H15.35" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"></path>
            <path d="M17.5 15.5H17.6" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"></path>
            <path d="M7.25 7.25H16.75C18.1813 7.25 19.4201 8.24412 19.7314 9.64116L20.7034 14.0045C21.1934 16.2048 19.5193 18.25 17.2651 18.25C16.3112 18.25 15.3978 17.8635 14.7335 17.1787L13.5658 15.975H10.4342L9.26649 17.1787C8.60222 17.8635 7.6888 18.25 6.73491 18.25C4.48069 18.25 2.80663 16.2048 3.29662 14.0045L4.26864 9.64116C4.57993 8.24412 5.81872 7.25 7.25 7.25Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('pawn')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="12" cy="7.25" r="2.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></circle>
            <path d="M10.5 11.25H13.5M10.5 11.25C10.5 14.25 8.75 15.25 8 19.75H16C15.25 15.25 13.5 14.25 13.5 11.25M6.75 19.75H17.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('lightbulb')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 3.75C8.9 3.75 6.75 6 6.75 8.75C6.75 10.6 7.65 11.9 8.75 12.95C9.3 13.5 9.75 14.2 9.75 15V15.25H14.25V15C14.25 14.2 14.7 13.5 15.25 12.95C16.35 11.9 17.25 10.6 17.25 8.75C17.25 6 15.1 3.75 12 3.75Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M10 18H14M10.75 20.25H13.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('undo')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M9.5 6.5L5 11L9.5 15.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M5 11H14.25C16.8 11 19 13.1 19 15.75C19 18.35 16.9 19.5 14.5 19.5H11" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('flag')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M6 20.25V4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M6 4.75H17.5L15 8.75L17.5 12.75H6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('shuffle')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4 7.25H6.5C8 7.25 9 8 10 9.5L13 14.5C14 16 15 16.75 16.5 16.75H20M4 16.75H6.5C8 16.75 9 16 10 14.5M13 9.5C14 8 15 7.25 16.5 7.25H20" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M17.75 4.75L20.25 7.25L17.75 9.75M17.75 14.25L20.25 16.75L17.75 19.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('sparkles')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 3.75L13.55 8.45L18.25 10L13.55 11.55L12 16.25L10.45 11.55L5.75 10L10.45 8.45L12 3.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M18 14.75L18.72 16.78L20.75 17.5L18.72 18.22L18 20.25L17.28 18.22L15.25 17.5L17.28 16.78L18 14.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M5.75 14.75L6.22 16.03L7.5 16.5L6.22 16.97L5.75 18.25L5.28 16.97L4 16.5L5.28 16.03L5.75 14.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('shield-check')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 3.25L19.25 6.25V11.75C19.25 16.1 16.27 19.91 12 20.75C7.73 19.91 4.75 16.1 4.75 11.75V6.25L12 3.25Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M8.75 12.1L10.75 14.1L15.5 9.35" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('telegram')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M20.25 4.75L17.1 19.25C16.96 19.89 16.18 20.13 15.72 19.68L11.85 15.88L9.67 18.02C9.18 18.5 8.35 18.25 8.21 17.58L7.35 13.5L3.87 12.38C3.14 12.14 3.08 11.14 3.78 10.82L19.08 3.87C19.72 3.58 20.4 4.06 20.25 4.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M7.5 13.45L15.5 8.25L11.85 15.88" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('paper-airplane')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M20.25 4.75L4.75 11.45C4.05 11.75 4.08 12.75 4.8 13L10.3 14.9L12.2 20.4C12.45 21.12 13.45 21.15 13.75 20.45L20.25 4.75Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"></path>
            <path d="M10.45 14.75L20.25 4.75" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
        </svg>
        @break

    @case('paperclip')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M9.75 12.75L15.78 6.72C17.0441 5.45595 19.0931 5.45595 20.3572 6.72C21.6212 7.98405 21.6212 10.033 20.3572 11.2971L12.03 19.6242C10.1503 21.5039 7.10258 21.5039 5.22289 19.6242C3.34319 17.7445 3.34319 14.6968 5.22289 12.8171L13.1967 4.84331C14.4608 3.57926 16.5097 3.57926 17.7738 4.84331C19.0379 6.10736 19.0379 8.15632 17.7738 9.42037L10.1036 17.0905C9.36769 17.8264 8.17465 17.8264 7.43872 17.0905C6.7028 16.3546 6.7028 15.1615 7.43872 14.4256L14.0485 7.81584" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('thumb-up')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M7.5 10.75L11 3.75C12.1046 3.75 13 4.64543 13 5.75V9.25H18.25C19.3546 9.25 20.1861 10.2568 19.9695 11.34L18.7695 17.34C18.6026 18.1745 17.87 18.775 17.0195 18.775H7.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M7.5 10.75H5.75C5.19772 10.75 4.75 11.1977 4.75 11.75V17.775C4.75 18.3273 5.19772 18.775 5.75 18.775H7.5V10.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('thumb-down')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M16.5 13.25L13 20.25C11.8954 20.25 11 19.3546 11 18.25V14.75H5.75C4.64543 14.75 3.81386 13.7432 4.03049 12.66L5.23049 6.66C5.39737 5.82547 6.12996 5.225 6.98049 5.225H16.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M16.5 13.25H18.25C18.8023 13.25 19.25 12.8023 19.25 12.25V6.225C19.25 5.67272 18.8023 5.225 18.25 5.225H16.5V13.25Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('smile')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M21 12C21 16.9706 16.9706 21 12 21C7.02944 21 3 16.9706 3 12C3 7.02944 7.02944 3 12 3C16.9706 3 21 7.02944 21 12Z" stroke="currentColor" stroke-width="1.8"></path>
            <path d="M8.5 14.25C9.38645 15.4552 10.6314 16.125 12 16.125C13.3686 16.125 14.6136 15.4552 15.5 14.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M9 10.25H9.01M15 10.25H15.01" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"></path>
        </svg>
        @break

    @case('play-circle')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path fill-rule="evenodd" clip-rule="evenodd" d="M12 3.25C7.16751 3.25 3.25 7.16751 3.25 12C3.25 16.8325 7.16751 20.75 12 20.75C16.8325 20.75 20.75 16.8325 20.75 12C20.75 7.16751 16.8325 3.25 12 3.25ZM4.75 12C4.75 7.99694 7.99694 4.75 12 4.75C16.0031 4.75 19.25 7.99694 19.25 12C19.25 16.0031 16.0031 19.25 12 19.25C7.99694 19.25 4.75 16.0031 4.75 12ZM10.25 8.94037C10.25 8.24338 11.0148 7.82724 11.5953 8.22353L15.8453 11.2832C16.3584 11.6408 16.3584 12.3592 15.8453 12.7168L11.5953 15.7765C11.0148 16.1728 10.25 15.7566 10.25 15.0596V8.94037Z" fill="currentColor"></path>
        </svg>
        @break

    @case('credit-card')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4.75 7.75C4.75 6.64543 5.64543 5.75 6.75 5.75H17.25C18.3546 5.75 19.25 6.64543 19.25 7.75V16.25C19.25 17.3546 18.3546 18.25 17.25 18.25H6.75C5.64543 18.25 4.75 17.3546 4.75 16.25V7.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M4.75 9.75H19.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M7.75 14.75H10.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('banknote')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4.75 7.75C4.75 6.64543 5.64543 5.75 6.75 5.75H17.25C18.3546 5.75 19.25 6.64543 19.25 7.75V16.25C19.25 17.3546 18.3546 18.25 17.25 18.25H6.75C5.64543 18.25 4.75 17.3546 4.75 16.25V7.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M8.25 8.75H7.75C7.19772 8.75 6.75 9.19772 6.75 9.75V10.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M15.75 15.25H16.25C16.8023 15.25 17.25 14.8023 17.25 14.25V13.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M12 14.25C13.2426 14.25 14.25 13.2426 14.25 12C14.25 10.7574 13.2426 9.75 12 9.75C10.7574 9.75 9.75 10.7574 9.75 12C9.75 13.2426 10.7574 14.25 12 14.25Z" stroke="currentColor" stroke-width="1.7"></path>
        </svg>
        @break

    @case('crown')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M5.75 18.25H18.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M6.5 15.75L5.25 7.25L9.35 10.75L12 5.75L14.65 10.75L18.75 7.25L17.5 15.75H6.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M12 13.25H12.01" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"></path>
        </svg>
        @break

    @case('gift')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4.75 10.25H19.25V18C19.25 19.1046 18.3546 20 17.25 20H6.75C5.64543 20 4.75 19.1046 4.75 18V10.25Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M3.75 7.5C3.75 6.67157 4.42157 6 5.25 6H18.75C19.5784 6 20.25 6.67157 20.25 7.5V10.25H3.75V7.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M12 6V20" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M12 6C11.4 4.5 10.55 3.75 9.75 3.75C8.92157 3.75 8.25 4.42157 8.25 5.25C8.25 6.07843 8.92157 6.75 9.75 6.75H12V6Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M12 6C12.6 4.5 13.45 3.75 14.25 3.75C15.0784 3.75 15.75 4.42157 15.75 5.25C15.75 6.07843 15.0784 6.75 14.25 6.75H12V6Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('keyboard')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4.75 7.5C4.75 6.39543 5.64543 5.5 6.75 5.5H17.25C18.3546 5.5 19.25 6.39543 19.25 7.5V16.5C19.25 17.6046 18.3546 18.5 17.25 18.5H6.75C5.64543 18.5 4.75 17.6046 4.75 16.5V7.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M7.75 9.25H7.76M10.25 9.25H10.26M12.75 9.25H12.76M15.25 9.25H15.26M16.25 12H16.26M8.75 12H8.76M11.25 12H11.26M13.75 12H13.76M9 14.75H15" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"></path>
        </svg>
        @break

    @case('sun')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 4V2.75M12 21.25V20M20 12H21.25M2.75 12H4M17.66 6.34L18.54 5.46M5.46 18.54L6.34 17.66M17.66 17.66L18.54 18.54M5.46 5.46L6.34 6.34" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M12 16.25C14.3472 16.25 16.25 14.3472 16.25 12C16.25 9.65279 14.3472 7.75 12 7.75C9.65279 7.75 7.75 9.65279 7.75 12C7.75 14.3472 9.65279 16.25 12 16.25Z" stroke="currentColor" stroke-width="1.8"></path>
        </svg>
        @break

    @case('monitor')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="3.25" y="4.25" width="17.5" height="12.5" rx="2" stroke="currentColor" stroke-width="1.7"></rect>
            <path d="M8.5 20H15.5M12 16.75V20" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('moon')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M20.25 15.25A8.5 8.5 0 0 1 8.75 3.75 8.5 8.5 0 1 0 20.25 15.25Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('x')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M6.75 6.75L17.25 17.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M17.25 6.75L6.75 17.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
        </svg>
        @break

    @case('warning')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M10.6 4.35L3.15 17.25C2.58 18.25 3.3 19.5 4.45 19.5H19.55C20.7 19.5 21.42 18.25 20.85 17.25L13.4 4.35C12.82 3.35 11.18 3.35 10.6 4.35Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M12 8.75V13" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M12 16.25H12.01" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"></path>
        </svg>
        @break

    @case('copy')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M8.75 8.75H17.25C18.3546 8.75 19.25 9.64543 19.25 10.75V17.25C19.25 18.3546 18.3546 19.25 17.25 19.25H10.75C9.64543 19.25 8.75 18.3546 8.75 17.25V8.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M5.75 15.25H5.25C4.42157 15.25 3.75 14.5784 3.75 13.75V5.75C3.75 4.64543 4.64543 3.75 5.75 3.75H13.75C14.5784 3.75 15.25 4.42157 15.25 5.25V5.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('check')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M5.75 12.35L10.1 16.75L18.25 7.75" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('cookie')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M21.25 12C21.25 17.1086 17.1086 21.25 12 21.25C6.89137 21.25 2.75 17.1086 2.75 12C2.75 6.89137 6.89137 2.75 12 2.75C12 4.68 13.57 6.25 15.5 6.25C15.5 7.9 16.85 9.25 18.5 9.25C19.9 9.25 21.25 10.6 21.25 12Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M9 9.5H9.01" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"></path>
            <path d="M8.25 15H8.26" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"></path>
            <path d="M14 14.25H14.01" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"></path>
        </svg>
        @break

    @case('infinity')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M7.75 15.25C5.95507 15.25 4.5 13.7949 4.5 12C4.5 10.2051 5.95507 8.75 7.75 8.75C9.15 8.75 10.18 9.55 11.25 10.88L12.75 13.12C13.82 14.45 14.85 15.25 16.25 15.25C18.0449 15.25 19.5 13.7949 19.5 12C19.5 10.2051 18.0449 8.75 16.25 8.75C14.85 8.75 13.82 9.55 12.75 10.88L11.25 13.12C10.18 14.45 9.15 15.25 7.75 15.25Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('youtube')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M20.3 8.15C20.12 7.43 19.55 6.86 18.83 6.67C17.55 6.33 12 6.33 12 6.33C12 6.33 6.45 6.33 5.17 6.67C4.45 6.86 3.88 7.43 3.7 8.15C3.36 9.46 3.36 12.18 3.36 12.18C3.36 12.18 3.36 14.9 3.7 16.21C3.88 16.93 4.45 17.5 5.17 17.69C6.45 18.03 12 18.03 12 18.03C12 18.03 17.55 18.03 18.83 17.69C19.55 17.5 20.12 16.93 20.3 16.21C20.64 14.9 20.64 12.18 20.64 12.18C20.64 12.18 20.64 9.46 20.3 8.15Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M10.5 14.5V9.85L14.5 12.18L10.5 14.5Z" fill="currentColor"></path>
        </svg>
        @break

    @case('brand-x')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path fill-rule="evenodd" clip-rule="evenodd" d="M3.5 3.25H9.06L12.83 8.61L17.44 3.25H19.83L13.94 10.1L20.5 19.5H14.94L10.94 13.81L6.05 19.5H3.66L9.83 12.32L3.5 3.25ZM6.4 4.85L15.77 17.9H17.6L8.23 4.85H6.4Z" fill="currentColor"></path>
        </svg>
        @break
    @case('instagram')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M8 4.75H16C17.7949 4.75 19.25 6.20507 19.25 8V16C19.25 17.7949 17.7949 19.25 16 19.25H8C6.20507 19.25 4.75 17.7949 4.75 16V8C4.75 6.20507 6.20507 4.75 8 4.75Z" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M12 15.25C13.7949 15.25 15.25 13.7949 15.25 12C15.25 10.2051 13.7949 8.75 12 8.75C10.2051 8.75 8.75 10.2051 8.75 12C8.75 13.7949 10.2051 15.25 12 15.25Z" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M16.45 7.65H16.55" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"></path>
        </svg>
        @break

    @case('facebook')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M14 8.5H15.75V5.75H13.7C11.45 5.75 10 7.22 10 9.45V11H8.25V13.75H10V20.25H12.9V13.75H15.15L15.55 11H12.9V9.65C12.9 8.93 13.28 8.5 14 8.5Z" fill="currentColor"></path>
            <path d="M12 21.25C17.1086 21.25 21.25 17.1086 21.25 12C21.25 6.89137 17.1086 2.75 12 2.75C6.89137 2.75 2.75 6.89137 2.75 12C2.75 17.1086 6.89137 21.25 12 21.25Z" stroke="currentColor" stroke-width="1.5"></path>
        </svg>
        @break

    @case('mail')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M5.75 6.75H18.25C19.3546 6.75 20.25 7.64543 20.25 8.75V16.75C20.25 17.8546 19.3546 18.75 18.25 18.75H5.75C4.64543 18.75 3.75 17.8546 3.75 16.75V8.75C3.75 7.64543 4.64543 6.75 5.75 6.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M4.25 8L10.8 12.72C11.52 13.24 12.48 13.24 13.2 12.72L19.75 8" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('support')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M5.25 6.75C5.25 5.64543 6.14543 4.75 7.25 4.75H16.75C17.8546 4.75 18.75 5.64543 18.75 6.75V13.25C18.75 14.3546 17.8546 15.25 16.75 15.25H11.25L7.25 19.25V15.25C6.14543 15.25 5.25 14.3546 5.25 13.25V6.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M8.75 8.75H15.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M8.75 11.25H13.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('settings')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path fill-rule="evenodd" clip-rule="evenodd" d="M19.14,12.94c0.04-0.3,0.06-0.61,0.06-0.94c0-0.32-0.02-0.64-0.07-0.94l2.03-1.58c0.18-0.14,0.23-0.41,0.12-0.61l-1.92-3.32c-0.12-0.22-0.37-0.29-0.59-0.22l-2.39,0.96c-0.5-0.38-1.03-0.7-1.62-0.94L14.4,2.81c-0.04-0.24-0.24-0.41-0.48-0.41h-3.84c-0.24,0-0.43,0.17-0.47,0.41L9.25,5.35C8.66,5.59,8.12,5.92,7.63,6.29L5.24,5.33c-0.22-0.08-0.47,0-0.59,0.22L2.74,8.87C2.62,9.08,2.66,9.34,2.86,9.48l2.03,1.58C4.84,11.36,4.8,11.69,4.8,12s0.02,0.64,0.07,0.94l-2.03,1.58c-0.18,0.14-0.23,0.41-0.12,0.61l1.92,3.32c0.12,0.22,0.37,0.29,0.59,0.22l2.39-0.96c0.5,0.38,1.03,0.7,1.62,0.94l0.36,2.54c0.05,0.24,0.24,0.41,0.48,0.41h3.84c0.24,0,0.44-0.17,0.47-0.41l0.36-2.54c0.59-0.24,1.13-0.56,1.62-0.94l2.39,0.96c0.22,0.08,0.47,0,0.59-0.22l1.92-3.32c0.12-0.22,0.07-0.47-0.12-0.61L19.14,12.94z M12,15.6c-1.98,0-3.6-1.62-3.6-3.6s1.62-3.6,3.6-3.6s3.6,1.62,3.6,3.6S13.98,15.6,12,15.6z" fill="currentColor" stroke="none"></path>
        </svg>
        @break

    @case('share')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M15.75 8.25C17.4069 8.25 18.75 6.90685 18.75 5.25C18.75 3.59315 17.4069 2.25 15.75 2.25C14.0931 2.25 12.75 3.59315 12.75 5.25C12.75 6.90685 14.0931 8.25 15.75 8.25Z" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M6.75 14.25C8.40685 14.25 9.75 12.9069 9.75 11.25C9.75 9.59315 8.40685 8.25 6.75 8.25C5.09315 8.25 3.75 9.59315 3.75 11.25C3.75 12.9069 5.09315 14.25 6.75 14.25Z" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M15.75 21.75C17.4069 21.75 18.75 20.4069 18.75 18.75C18.75 17.0931 17.4069 15.75 15.75 15.75C14.0931 15.75 12.75 17.0931 12.75 18.75C12.75 20.4069 14.0931 21.75 15.75 21.75Z" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M9.42 12.76L13.08 17.24" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M9.42 9.74L13.08 5.26" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('globe')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 21C16.9706 21 21 16.9706 21 12C21 7.02944 16.9706 3 12 3C7.02944 3 3 7.02944 3 12C3 16.9706 7.02944 21 12 21Z" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M3.75 12H20.25" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M12 3C14.24 5.43 15.51 8.6 15.58 12C15.51 15.4 14.24 18.57 12 21C9.76 18.57 8.49 15.4 8.42 12C8.49 8.6 9.76 5.43 12 3Z" stroke="currentColor" stroke-width="1.7"></path>
        </svg>
        @break

    @case('lock')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="5.25" y="10.25" width="13.5" height="10" rx="2.2" stroke="currentColor" stroke-width="1.7"></rect>
            <path d="M8.25 10.25V8.5C8.25 6.29086 10.0409 4.5 12.25 4.5H11.75C13.9591 4.5 15.75 6.29086 15.75 8.5V10.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('logout')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M13.25 7.25V6.25C13.25 5.14543 12.3546 4.25 11.25 4.25H6.75C5.64543 4.25 4.75 5.14543 4.75 6.25V17.75C4.75 18.8546 5.64543 19.75 6.75 19.75H11.25C12.3546 19.75 13.25 18.8546 13.25 17.75V16.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M10.75 12H19.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M16.25 8.75L19.25 12L16.25 15.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('archive')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4.75 6.75C4.75 5.64543 5.64543 4.75 6.75 4.75H17.25C18.3546 4.75 19.25 5.64543 19.25 6.75V8.25H4.75V6.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M6.25 9.25H17.75V16.75C17.75 17.8546 16.8546 18.75 15.75 18.75H8.25C7.14543 18.75 6.25 17.8546 6.25 16.75V9.25Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M9.5 12H14.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('folder')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4.75 7.75C4.75 6.64543 5.64543 5.75 6.75 5.75H10.4L12.1 7.25H17.25C18.3546 7.25 19.25 8.14543 19.25 9.25V16.75C19.25 17.8546 18.3546 18.75 17.25 18.75H6.75C5.64543 18.75 4.75 17.8546 4.75 16.75V7.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('tag')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4.75 10.2V5.75H9.2L18.75 15.3L15.3 18.75L4.75 10.2Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M8.25 8.25H8.26" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"></path>
        </svg>
        @break

    @case('search')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M10.75 18.25C14.8921 18.25 18.25 14.8921 18.25 10.75C18.25 6.60786 14.8921 3.25 10.75 3.25C6.60786 3.25 3.25 6.60786 3.25 10.75C3.25 14.8921 6.60786 18.25 10.75 18.25Z" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M16.5 16.5L20.75 20.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('layout-grid')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="4.5" y="4.5" width="6.5" height="6.5" rx="1.5" stroke="currentColor" stroke-width="1.7"></rect>
            <rect x="13" y="4.5" width="6.5" height="6.5" rx="1.5" stroke="currentColor" stroke-width="1.7"></rect>
            <rect x="4.5" y="13" width="6.5" height="6.5" rx="1.5" stroke="currentColor" stroke-width="1.7"></rect>
            <rect x="13" y="13" width="6.5" height="6.5" rx="1.5" stroke="currentColor" stroke-width="1.7"></rect>
        </svg>
        @break

    @case('list')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M9 7H19" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M9 12H19" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M9 17H19" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M5 7H5.01M5 12H5.01M5 17H5.01" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"></path>
        </svg>
        @break

    @case('menu')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4.75 6.75H19.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M4.75 12H12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M4.75 17.25H19.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
        </svg>
        @break

    @case('chevron-down')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M6.75 9.5L12 14.75L17.25 9.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('dots-horizontal')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M6 12H6.01M12 12H12.01M18 12H18.01" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"></path>
        </svg>
        @break

    @case('info')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 21C16.9706 21 21 16.9706 21 12C21 7.02944 16.9706 3 12 3C7.02944 3 3 7.02944 3 12C3 16.9706 7.02944 21 12 21Z" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M12 10.75V15.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M12 8.25H12.01" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"></path>
        </svg>
        @break

    @case('flask')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M9.75 3.75H14.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M10.25 3.75V9.5L5.6 17.2C5.02 18.16 5.72 19.4 6.85 19.4H17.15C18.28 19.4 18.98 18.16 18.4 17.2L13.75 9.5V3.75" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M7.5 14.25H16.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('atom')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="12" cy="12" r="1.6" fill="currentColor"></circle>
            <ellipse cx="12" cy="12" rx="9" ry="4" stroke="currentColor" stroke-width="1.7"></ellipse>
            <ellipse cx="12" cy="12" rx="9" ry="4" stroke="currentColor" stroke-width="1.7" transform="rotate(60 12 12)"></ellipse>
            <ellipse cx="12" cy="12" rx="9" ry="4" stroke="currentColor" stroke-width="1.7" transform="rotate(120 12 12)"></ellipse>
        </svg>
        @break

    @case('leaf')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M5 19C4.5 14 6 8 11 6C14 4.8 17.5 5 19.5 5C19.5 7 19.7 10.5 18.5 13.5C16.5 18.5 10 20 5 19Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M5 19C7 14 10.5 10 15.5 8" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('code')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M8.75 8.5L5.25 12L8.75 15.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M15.25 8.5L18.75 12L15.25 15.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M13.25 6L10.75 18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
        </svg>
        @break

    @case('map')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M9.25 4.75L4.75 6.5V19.25L9.25 17.5L14.75 19.25L19.25 17.5V4.75L14.75 6.5L9.25 4.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M9.25 4.75V17.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M14.75 6.5V19.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('feather')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M19 5C16.5 4.75 12.5 5.5 9.75 8.25C7 11 6.5 15 6.75 17.5L4.75 19.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M18.5 5.5C18.75 8 18 12 15.25 14.75C12.5 17.5 8.5 18 6 17.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M8.5 15.5H14.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('users')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="9" cy="8.5" r="3" stroke="currentColor" stroke-width="1.7"></circle>
            <path d="M3.75 18.5C3.75 15.6 6.1 13.75 9 13.75C11.9 13.75 14.25 15.6 14.25 18.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M16 6.1C17.4 6.5 18.4 7.8 18.4 9.3C18.4 10.8 17.4 12.1 16 12.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M17 14C19.1 14.5 20.25 16.1 20.25 18.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('bolt')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M13 2.75L4.75 13.25H11L10 21.25L19.25 10.5H12.5L13 2.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('qr-code')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="4.25" y="4.25" width="6" height="6" rx="1.2" stroke="currentColor" stroke-width="1.6"></rect>
            <rect x="13.75" y="4.25" width="6" height="6" rx="1.2" stroke="currentColor" stroke-width="1.6"></rect>
            <rect x="4.25" y="13.75" width="6" height="6" rx="1.2" stroke="currentColor" stroke-width="1.6"></rect>
            <path d="M13.75 13.75H16.5V16.5M19.75 13.75V13.76M16.75 19.75H19.75V16.75M13.75 19.75V19.76" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('bar-chart')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4.75 19.25H19.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M7.5 19V11.75" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M12 19V6.75" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M16.5 19V14.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
        </svg>
        @break

    @case('image')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="4.25" y="5.25" width="15.5" height="13.5" rx="2" stroke="currentColor" stroke-width="1.7"></rect>
            <circle cx="9" cy="10" r="1.5" stroke="currentColor" stroke-width="1.7"></circle>
            <path d="M5 16.5L9.5 12.5L13 15L16.25 12L19 15" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('fullscreen-enter')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M9.25 4.75H4.75V9.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M14.75 4.75H19.25V9.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M19.25 14.75V19.25H14.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M9.25 19.25H4.75V14.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('fullscreen-exit')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4.75 9.25H9.25V4.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M19.25 9.25H14.75V4.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M19.25 14.75H14.75V19.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M4.75 14.75H9.25V19.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('volume-high')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M11.75 4.75L7 9H4.75C4.19772 9 3.75 9.44772 3.75 10V14C3.75 14.5523 4.19772 15 4.75 15H7L11.75 19.25V4.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M15.5 9.25C16.25 10 16.6 10.95 16.6 12C16.6 13.05 16.25 14 15.5 14.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M18 6.75C19.4 8.15 20.1 9.95 20.1 12C20.1 14.05 19.4 15.85 18 17.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('volume-off')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M11.75 4.75L7 9H4.75C4.19772 9 3.75 9.44772 3.75 10V14C3.75 14.5523 4.19772 15 4.75 15H7L11.75 19.25V4.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M15.75 10L20.25 14.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M20.25 10L15.75 14.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('trophy')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M7.25 4.75H16.75V10C16.75 12.6234 14.6234 14.75 12 14.75C9.37665 14.75 7.25 12.6234 7.25 10V4.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M7.25 6.75H5C4.31 6.75 3.75 7.31 3.75 8C3.75 9.79 5.21 11.25 7 11.25H7.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M16.75 6.75H19C19.69 6.75 20.25 7.31 20.25 8C20.25 9.79 18.79 11.25 17 11.25H16.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M12 14.75V17.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M8.25 19.25H15.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M9.75 19.25C9.75 18.15 10.65 17.25 11.75 17.25H12.25C13.35 17.25 14.25 18.15 14.25 19.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('music')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M9.25 17.25V5.75L19.25 3.75V15.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M6.75 20.25C8.13071 20.25 9.25 19.1307 9.25 17.75C9.25 16.3693 8.13071 15.25 6.75 15.25C5.36929 15.25 4.25 16.3693 4.25 17.75C4.25 19.1307 5.36929 20.25 6.75 20.25Z" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M16.75 18.25C18.1307 18.25 19.25 17.1307 19.25 15.75C19.25 14.3693 18.1307 13.25 16.75 13.25C15.3693 13.25 14.25 14.3693 14.25 15.75C14.25 17.1307 15.3693 18.25 16.75 18.25Z" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M9.25 9.25L19.25 7.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('play')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M8.75 5.75L18.25 12L8.75 18.25V5.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('pause')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M9.25 5.75V18.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M14.75 5.75V18.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('column-insert')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="3.75" y="4.25" width="6.5" height="15.5" rx="1.75" stroke="currentColor" stroke-width="1.7"></rect>
            <path d="M13.25 12H20.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M17.75 9.25L20.25 12L17.75 14.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('row-insert')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="4.25" y="3.75" width="15.5" height="6.5" rx="1.75" stroke="currentColor" stroke-width="1.7"></rect>
            <path d="M12 13.25V20.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M9.25 17.75L12 20.25L14.75 17.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('row-remove')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="4.25" y="3.75" width="15.5" height="6.5" rx="1.75" stroke="currentColor" stroke-width="1.7"></rect>
            <path d="M12 20.25V13.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M9.25 16L12 13.25L14.75 16" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('text-lines')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M5.75 7H18.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M5.75 12H18.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M5.75 17H13.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('blank-line')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4.25 12H8.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M15.25 12H19.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M10.75 12H13.25" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-dasharray="0.1 3"></path>
        </svg>
        @break

    @case('heart-solid')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 20.6C11.6 20.6 11.2 20.5 10.9 20.2C6.2 16.5 2.8 13.5 2.8 9.6C2.8 6.6 5.1 4.3 8 4.3C9.6 4.3 11.1 5 12 6.2C12.9 5 14.4 4.3 16 4.3C18.9 4.3 21.2 6.6 21.2 9.6C21.2 13.5 17.8 16.5 13.1 20.2C12.8 20.5 12.4 20.6 12 20.6Z" fill="currentColor"></path>
        </svg>
        @break

    @case('star-solid')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path fill-rule="evenodd" clip-rule="evenodd" d="M12 2.6l2.9 6 6.5.9-4.7 4.6 1.1 6.5L12 17.5l-5.8 3.1 1.1-6.5L2.6 9.5l6.5-.9z" fill="currentColor"></path>
        </svg>
        @break

    @case('ranking-star')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 2.75L12.94 5.31L15.66 5.41L13.52 7.09L14.26 9.71L12 8.2L9.74 9.71L10.48 7.09L8.34 5.41L11.06 5.31L12 2.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M3.75 20.25H20.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M4.75 20.25V15.75H9.25V20.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M9.25 20.25V12.75H14.75V20.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M14.75 20.25V16.75H19.25V20.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('fire')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 2.75C12 2.75 13.1 5.6 15.05 7.55C17.05 9.55 18.25 11.5 18.25 13.9C18.25 17.35 15.45 20.25 12 20.25C8.55 20.25 5.75 17.35 5.75 13.9C5.75 11.6 6.75 9.85 8.35 8.35C8.6 9.55 9.3 10.35 10.15 10.35C10.15 7.35 10.75 4.6 12 2.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M12 20.25C10.34 20.25 9 19.05 9 17.5C9 15.85 10.15 15 10.9 13.6C11.85 15.2 15 15.75 15 17.5C15 19.05 13.66 20.25 12 20.25Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('shapes')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M7.5 3.75L11 9.75H4L7.5 3.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <circle cx="17" cy="7" r="3.25" stroke="currentColor" stroke-width="1.7"></circle>
            <rect x="8.75" y="13.25" width="7" height="7" rx="1.6" stroke="currentColor" stroke-width="1.7"></rect>
        </svg>
        @break

    @case('hashtag')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M5 9.25H19" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M4.5 14.75H18.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M10.5 4.75L8.75 19.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M15.5 4.75L13.75 19.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('link')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M10.25 13.75C10.9 14.62 11.93 15.14 13.02 15.15C13.92 15.16 14.79 14.81 15.43 14.18L18.43 11.18C19.74 9.82 19.72 7.66 18.39 6.32C17.05 4.99 14.89 4.97 13.53 6.28L11.81 7.99" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M13.75 10.25C13.1 9.38 12.07 8.86 10.98 8.85C10.08 8.84 9.21 9.19 8.57 9.82L5.57 12.82C4.26 14.18 4.28 16.34 5.61 17.68C6.95 19.01 9.11 19.03 10.47 17.72L12.18 16.01" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('layer-group')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 3.75L20.25 8L12 12.25L3.75 8L12 3.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M4.75 11.25L12 15L19.25 11.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M4.75 14.75L12 18.5L19.25 14.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('gauge-high')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="12" cy="12" r="8.25" stroke="currentColor" stroke-width="1.7"></circle>
            <path d="M12 12L15.75 8.75" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M12 3.75V5.25M6.7 6.7L7.75 7.75M17.3 6.7L16.25 7.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M12 12H12.01" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"></path>
        </svg>
        @break

    @case('delete-left')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M9.4 5.75H18.25C19.3546 5.75 20.25 6.64543 20.25 7.75V16.25C20.25 17.3546 19.3546 18.25 18.25 18.25H9.4C8.85 18.25 8.32 18.03 7.93 17.63L3.68 13.38C2.9 12.6 2.9 11.4 3.68 10.62L7.93 6.37C8.32 5.97 8.85 5.75 9.4 5.75Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M11.75 9.75L16.25 14.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M16.25 9.75L11.75 14.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
        </svg>
        @break

    @case('magnifying-glass-plus')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M10.75 18.25C14.8921 18.25 18.25 14.8921 18.25 10.75C18.25 6.60786 14.8921 3.25 10.75 3.25C6.60786 3.25 3.25 6.60786 3.25 10.75C3.25 14.8921 6.60786 18.25 10.75 18.25Z" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M16.5 16.5L20.75 20.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M10.75 7.75V13.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M7.75 10.75H13.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('magnifying-glass-minus')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M10.75 18.25C14.8921 18.25 18.25 14.8921 18.25 10.75C18.25 6.60786 14.8921 3.25 10.75 3.25C6.60786 3.25 3.25 6.60786 3.25 10.75C3.25 14.8921 6.60786 18.25 10.75 18.25Z" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M16.5 16.5L20.75 20.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M7.75 10.75H13.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('question-circle')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 21C16.9706 21 21 16.9706 21 12C21 7.02944 16.9706 3 12 3C7.02944 3 3 7.02944 3 12C3 16.9706 7.02944 21 12 21Z" stroke="currentColor" stroke-width="1.7"></path>
            <path d="M9.75 9.4C9.75 8.16 10.76 7.15 12 7.15C13.24 7.15 14.25 8.16 14.25 9.4C14.25 10.5 13.46 11.42 12.42 11.61C12.17 11.66 12 11.88 12 12.13V13.25" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"></path>
            <path d="M12 16.25H12.01" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"></path>
        </svg>
        @break

    @case('wheel')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.7"></circle>
            <path d="M12 3V6.4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <circle cx="12" cy="12" r="1.7" stroke="currentColor" stroke-width="1.7"></circle>
        </svg>
        @break

    @case('user-minus')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="9.5" cy="8" r="3.2" stroke="currentColor" stroke-width="1.7"></circle>
            <path d="M3.5 19.5C3.5 16.3 6.2 14.5 9.5 14.5C10.4 14.5 11.2 14.6 12 14.9" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M15 17.5H21" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('user')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="12" cy="8" r="3.25" stroke="currentColor" stroke-width="1.7"></circle>
            <path d="M5.75 19.5C5.75 16.4 8.5 14.5 12 14.5C15.5 14.5 18.25 16.4 18.25 19.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('robot')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="4.75" y="7.25" width="14.5" height="10.5" rx="2.5" stroke="currentColor" stroke-width="1.7"></rect>
            <path d="M12 4.75V7.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M12 3.75H12.01" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"></path>
            <path d="M9.25 11.25H9.26" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"></path>
            <path d="M14.75 11.25H14.76" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"></path>
            <path d="M9.5 14.75H14.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('login')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M10.75 7.25V6.25C10.75 5.14543 11.6454 4.25 12.75 4.25H17.25C18.3546 4.25 19.25 5.14543 19.25 6.25V17.75C19.25 18.8546 18.3546 19.75 17.25 19.75H12.75C11.6454 19.75 10.75 18.8546 10.75 17.75V16.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M4.75 12H13.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M10.25 8.75L13.25 12L10.25 15.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('key')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="8.25" cy="15.75" r="3.5" stroke="currentColor" stroke-width="1.7"></circle>
            <path d="M10.75 13.25L19.25 4.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M15.75 8.25L18.25 10.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('camera')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M9.6 5.35C9.87 4.97 10.32 4.75 10.79 4.75H13.21C13.68 4.75 14.13 4.97 14.4 5.35L15.4 6.75H17.25C18.3546 6.75 19.25 7.64543 19.25 8.75V16.25C19.25 17.3546 18.3546 18.25 17.25 18.25H6.75C5.64543 18.25 4.75 17.3546 4.75 16.25V8.75C4.75 7.64543 5.64543 6.75 6.75 6.75H8.6L9.6 5.35Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <circle cx="12" cy="12.25" r="3" stroke="currentColor" stroke-width="1.7"></circle>
        </svg>
        @break

    @case('tap')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M9.25 14V6.25C9.25 5.42 9.92 4.75 10.75 4.75C11.58 4.75 12.25 5.42 12.25 6.25V11.25L16.7 12.1C17.95 12.34 18.8 13.52 18.6 14.78L18.13 17.95C17.91 19.42 16.65 20.5 15.17 20.5H12.35C11.4 20.5 10.5 20.05 9.93 19.29L6.1 14.95C5.6 14.3 5.7 13.36 6.34 12.84C6.95 12.34 7.84 12.41 8.37 13L9.25 14Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"></path>
            <path d="M7.1 8.4C6.75 7.76 6.55 7.03 6.55 6.25C6.55 3.93 8.43 2.05 10.75 2.05C13.07 2.05 14.95 3.93 14.95 6.25C14.95 7.03 14.75 7.76 14.4 8.4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('microphone')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="9.25" y="3.75" width="5.5" height="10" rx="2.75" stroke="currentColor" stroke-width="1.7"></rect>
            <path d="M6.25 11.75C6.25 14.9 8.85 17.25 12 17.25C15.15 17.25 17.75 14.9 17.75 11.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M12 17.25V20.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('microphone-off')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="9.25" y="3.75" width="5.5" height="10" rx="2.75" stroke="currentColor" stroke-width="1.7"></rect>
            <path d="M6.25 11.75C6.25 14.9 8.85 17.25 12 17.25C15.15 17.25 17.75 14.9 17.75 11.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M12 17.25V20.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M4.75 19.25L19.25 4.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
        </svg>
        @break

    @case('hourglass')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M7.25 3.75H16.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M7.25 20.25H16.75" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"></path>
            <path d="M8.25 3.75V7.1C8.25 8.9 9.3 10.2 12 12C14.7 13.8 15.75 15.1 15.75 16.9V20.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M15.75 3.75V7.1C15.75 8.9 14.7 10.2 12 12C9.3 13.8 8.25 15.1 8.25 16.9V20.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('pen')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path data-nib d="M4.75 19.25L6.12 14.04L9.96 17.88L4.75 19.25Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M6.12 14.04L15.54 4.62C16.32 3.84 17.58 3.84 18.36 4.62L19.38 5.64C20.16 6.42 20.16 7.68 19.38 8.46L9.96 17.88L6.12 14.04Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M13.1 7.06L16.94 10.9" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('highlighter')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path data-nib d="M8.6 11.4L6.9 14.9L9.1 17.1L12.6 15.4L8.6 11.4Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M8.6 11.4L15.6 4.4C16.4 3.6 17.6 3.6 18.4 4.4L19.6 5.6C20.4 6.4 20.4 7.6 19.6 8.4L12.6 15.4L8.6 11.4Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path data-nib d="M4.75 20.25H19.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('eraser')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path data-nib d="M8.8 8.5L12.4 4.9C13.18 4.12 14.45 4.12 15.23 4.9L19.1 8.77C19.88 9.55 19.88 10.82 19.1 11.6L15.5 15.2L8.8 8.5Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M8.8 8.5L4.9 12.4C4.12 13.18 4.12 14.45 4.9 15.23L8.17 18.5H12.2L15.5 15.2L8.8 8.5Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M12.2 18.5H19.25" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('laser')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M4.75 19.25C9.5 19.25 7 13.75 10.75 12.75C12.2 12.35 13.1 11.9 13.9 10.9" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <circle data-nib cx="16" cy="8" r="3.25" stroke="currentColor" stroke-width="1.7"></circle>
        </svg>
        @break

    @case('blank-board')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M6.25 4.25H17.75C18.85 4.25 19.75 5.15 19.75 6.25V13.75C19.75 14.85 18.85 15.75 17.75 15.75H6.25C5.15 15.75 4.25 14.85 4.25 13.75V6.25C4.25 5.15 5.15 4.25 6.25 4.25Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M8 11.5C8.9 8.6 10.3 8.3 10.8 10C11.3 11.7 12.6 11.9 13.3 10.3C13.9 9 15 8.7 16 9.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M9.25 15.75L7.75 20M14.75 15.75L16.25 20" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('curtain')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path data-nib d="M4.25 11.5H19.75V17.25C19.75 18.35 18.85 19.25 17.75 19.25H6.25C5.15 19.25 4.25 18.35 4.25 17.25V11.5Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M4.25 11.5V6.75C4.25 5.65 5.15 4.75 6.25 4.75H17.75C18.85 4.75 19.75 5.65 19.75 6.75V11.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M10 14.75H14" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('redo')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M14.5 6.5L19 11L14.5 15.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
            <path d="M19 11H9.75C7.2 11 5 13.1 5 15.75C5 18.35 7.1 19.5 9.5 19.5H13" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('chevron-up')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M6.75 14.5L12 9.25L17.25 14.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        @break

    @case('circle')
        <svg {{ $attributes }} width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="12" cy="12" r="8.25" stroke="currentColor" stroke-width="1.7"></circle>
        </svg>
        @break
@endswitch
