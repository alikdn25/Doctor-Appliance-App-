{{-- The Google review request (December 8 task): a personal note, paragraphs and bold only. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head><meta charset="utf-8"></head>
<body>
@foreach ($paragraphs as $paragraph)
<p>{!! $paragraph !!}</p>
@endforeach
</body>
</html>
