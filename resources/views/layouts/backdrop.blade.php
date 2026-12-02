<div
    x-show="$store.sidebar.isMobileOpen"
    x-cloak
    x-transition.opacity
    @click="$store.sidebar.setMobileOpen(false)"
    aria-hidden="true"
    class="app-sidebar-backdrop fixed inset-0 z-[100020] bg-gray-900/55 backdrop-blur-[1px] xl:hidden"
></div>
