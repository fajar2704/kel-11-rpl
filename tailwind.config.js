/** Token dari desain Stitch. Ukuran teks memakai rem agar mengikuti pengaturan pengguna. */
const text = (size, line, spacing, weight) => [`${size / 16}rem`, { lineHeight: `${line / 16}rem`, letterSpacing: spacing, fontWeight: weight }];

module.exports = {
  content: ['./resources/views/**/*.blade.php', './public/js/*.js', './public/js/pages/**/*.js'],
  safelist: ['btn-primary', 'btn-danger', 'notice-success', 'notice-warning', 'notice-error'], // nama kelas yang disusun di core.js
  theme: {
    extend: {
      colors: {
        background: '#F7F5EF', 'on-background': '#16251F',
        surface: '#FFFFFF', 'on-surface': '#16251F', 'surface-container': '#EFECE4', 'on-surface-variant': '#505A54',
        outline: '#6C7770', 'outline-variant': '#D5DBD7',
        primary: '#07594D', 'primary-hover': '#06483E', 'on-primary': '#FFFFFF',
        success: '#07594D', 'success-container': '#E6F4EF',
        warning: '#714800', 'warning-container': '#FFF0CC',
        error: '#962E27', 'error-container': '#FCEDEA',
        'neutral-container': '#E9EDE9',
      },
      borderRadius: { control: '6px', card: '12px' },
      spacing: { 'space-1': '4px', 'space-2': '8px', 'space-3': '12px', 'space-4': '16px', 'space-6': '24px', 'space-8': '32px', 'space-12': '48px' },
      fontFamily: { sans: ['"Atkinson Hyperlegible Next"', 'system-ui', 'sans-serif'] },
      fontSize: {
        'ticket-lg': text(64, 72, '-0.5px', '700'), 'ticket-lg-mobile': text(48, 54, '-0.5px', '700'),
        'display-lg-mobile': text(32, 40, '-0.25px', '700'),
        'headline-lg': text(32, 40, '-0.25px', '700'), 'headline-lg-mobile': text(28, 34, '-0.25px', '700'),
        'title-lg': text(20, 28, '0', '700'),
        'body-md': text(16, 24, '0', '400'), 'body-sm': text(14, 20, '0', '400'),
        'label-lg': text(16, 24, '0', '600'), 'label-md': text(14, 20, '0', '600'),
      },
    },
  },
};
