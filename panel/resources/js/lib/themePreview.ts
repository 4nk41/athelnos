// The standard look, for previews of templates that leave a colour alone.
export const STANDARD_PREVIEW: Record<
    'light' | 'dark',
    Record<string, string>
> = {
    light: {
        panel: '#f3f3f1',
        frame: '#ffffff',
        card: '#ffffff',
        border: '#e7e7e4',
        text: '#151515',
        'text-muted': '#6b6b66',
        'text-faint': '#8e8e88',
        'nav-active-bg': '#ffffff',
        'primary-bg': '#171717',
        green: '#4f8a63',
        amber: '#a66f1f',
        red: '#b42318',
        chart: '#262626',
        'chart-empty': '#e7e7e4',
    },
    dark: {
        panel: '#000000',
        frame: '#000000',
        card: '#0c0c0c',
        border: '#1f1f1f',
        text: '#f5f5f5',
        'text-muted': '#a3a3a3',
        'text-faint': '#808080',
        'nav-active-bg': '#121212',
        'primary-bg': '#f5f5f5',
        green: '#9cc7ad',
        amber: '#d8b17a',
        red: '#e08f87',
        chart: '#d4d4d4',
        'chart-empty': '#1f1f1f',
    },
};
