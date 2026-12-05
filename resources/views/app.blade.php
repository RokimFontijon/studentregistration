<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>PUP Online Requirements System</title>
<link rel="icon" type="image/png" href="{{ asset('assets/logo.png') }}">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=JetBrains+Mono:wght@500&family=Space+Grotesk:wght@500;600;700&display=swap">
<link rel="stylesheet" href="{{ asset('assets/app.css') }}">
</head>
<body data-logo="{{ asset('assets/logo.png') }}">
<header class="top">
  <div class="top-in">
    <a class="brand" href="#login" aria-label="PUP Calauan home">
      <img class="logo" src="{{ asset('assets/logo.png') }}" alt="PUP logo" width="48" height="48">
      <span class="brand-text"><b>PUP Calauan</b><span>Online Requirements System</span></span>
    </a>
    <div class="nav" id="nav"></div>
  </div>
</header>
<div class="goldline" aria-hidden="true"></div>
<div class="wrap">
  <main id="app"><p class="loading">Loading</p></main>
  <footer><p class="muted small">Submit Form 137, PSA Birth Certificate, Good Moral Certificate and Medical Certificate for admission and enrollment verification.</p></footer>
</div>
<div id="toast" role="status" aria-live="polite"></div>
<script src="{{ asset('assets/app.js') }}"></script>
</body>
</html>
