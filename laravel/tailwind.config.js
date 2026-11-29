/**
 * Frabrilike design tokens (design skill: Color Palette, Spacing System, breakpoints).
 * `colors` replaces Tailwind's palette on purpose: no colour outside this set may be used.
 * Loaded from resources/css/app.css with @config (Tailwind v4).
 */
export default {
    content: ['./resources/views/**/*.blade.php', './resources/js/**/*.js'],
    theme: {
        colors: {
            transparent: 'transparent',
            current: 'currentColor',
            white: '#FFFFFF',
            primary: { DEFAULT: '#DC143C', hover: '#B01030', active: '#A00E2A' },
            secondary: '#1F2937',
            accent: '#059669',
            success: '#10B981',
            error: '#DC2626',
            warning: '#F59E0B',
            info: '#0EA5E9',
            background: '#FFFFFF',
            surface: '#F9FAFB',
            'text-primary': '#111827',
            'text-secondary': '#6B7280',
            'text-tertiary': '#9CA3AF',
            border: '#E5E7EB',
        },
        screens: {
            sm: '375px',
            md: '768px',
            lg: '1024px',
            xl: '1280px',
            '2xl': '1536px',
        },
        extend: {
            spacing: {
                xs: '4px',
                sm: '8px',
                md: '12px',
                lg: '16px',
                xl: '20px',
                '2xl': '24px',
                '3xl': '32px',
            },
            fontFamily: {
                sans: ['"Inter Variable"', 'Inter', '-apple-system', 'BlinkMacSystemFont', '"Segoe UI"', 'sans-serif'],
            },
            // Named widths. Do not use max-w-sm/xl/3xl etc.: in Tailwind v4 those resolve to
            // the spacing tokens above (max-w-3xl would be 32px).
            maxWidth: {
                page: '1280px',
                content: '768px',
                narrow: '576px',
            },
            borderRadius: {
                DEFAULT: '8px',
            },
        },
    },
};
