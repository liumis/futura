@php
    $jost = static function (string $file): string {
        return str_replace('\\', '/', resource_path('fonts/jost/'.$file));
    };
@endphp
<style>
    @font-face { font-family: 'Jost'; font-style: normal; font-weight: 400; src: url('{{ $jost('Jost-400-Book.ttf') }}') format('truetype'); }
    @font-face { font-family: 'Jost'; font-style: normal; font-weight: 500; src: url('{{ $jost('Jost-500-Medium.ttf') }}') format('truetype'); }
    @font-face { font-family: 'Jost'; font-style: normal; font-weight: 600; src: url('{{ $jost('Jost-600-Semi.ttf') }}') format('truetype'); }
    @font-face { font-family: 'Jost'; font-style: normal; font-weight: 700; src: url('{{ $jost('Jost-700-Bold.ttf') }}') format('truetype'); }
</style>
