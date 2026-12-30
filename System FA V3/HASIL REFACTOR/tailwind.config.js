/** @type {import('tailwindcss').Config} */
export default {
  content: [
    "./resources/**/*.blade.php",
    "./resources/**/*.js",
    "./resources/**/*.vue",
    "./public/js/**/*.js",
  ],
  safelist: [
    {
      pattern: /^(bg|text|border)-(slate|red|amber|orange|emerald|blue|indigo|purple|rose|sky)-(50|100|200|300|400|500|600|700|800|900)$/,
    },
  ],
  theme: {
    extend: {
      fontFamily: {
        sans: ['Roboto', '-apple-system', 'BlinkMacSystemFont', 'Segoe UI', 'Arial', 'sans-serif'],
        mono: ['Roboto', 'Arial', 'sans-serif'],
      }
    },
  },
  plugins: [],
}
