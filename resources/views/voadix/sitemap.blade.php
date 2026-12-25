{!! '<?xml version="1.0" encoding="UTF-8"?>' !!}
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
@foreach ($adresses as $a)<url><loc>{{ $a }}</loc></url>
@endforeach
</urlset>
