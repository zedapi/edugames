{{-- AsciiMath (MathJax 2.7.4) head snippet. Include inside <head> of any game
     play/builder screen that renders backtick-delimited math via QuizMathJax. --}}
<meta name="quiz-mathjax-src" content="{{ asset('assets/vendor/mathjax/MathJax.js?config=AM_CHTML-full') }}">
<script @if(! empty($cspNonce)) nonce="{{ $cspNonce }}" @endif>
    window.MathJax = window.MathJax || {
        jax: ['input/AsciiMath', 'output/CommonHTML'],
        extensions: ['asciimath2jax.js'],
        asciimath2jax: { delimiters: [['`', '`']] },
        showMathMenu: false,
        messageStyle: 'none',
    };
</script>
