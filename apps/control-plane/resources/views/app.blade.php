<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>PONLoka NMS</title>
<script>
document.documentElement.dataset.theme = localStorage.getItem('theme') || 'dark';
document.documentElement.lang = localStorage.getItem('locale') || 'id';
</script>
@vite('resources/js/app.ts')
@inertiaHead
</head>
<body>@inertia</body>
</html>
