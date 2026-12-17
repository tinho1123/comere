{{-- Largura da bobina (Configurações do Varejo › Cupom). Vem depois das regras de 80 mm e as sobrescreve. --}}
@php($paper = $company->retailSettings()->paperWidth())
        @page { size: {{ $paper }}mm auto; margin: 0; }
        .ticket, .actions { width: {{ $paper }}mm; }
@if ($paper === 58)
        .ticket { font-size: 10px; padding-left: 2.5mm; padding-right: 2.5mm; }
        .big { font-size: 13px; }
@endif
