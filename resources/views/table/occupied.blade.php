<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $table->name }} — {{ $table->company->name }}</title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    <script src="https://cdn.tailwindcss.com"></script>
    <style>body { background: #f8fafc; font-family: system-ui, sans-serif; }</style>
</head>
<body class="min-h-screen flex flex-col items-center justify-center px-4">

    <div class="w-full max-w-sm text-center">
        <div class="bg-white rounded-2xl shadow-sm border border-red-100 p-8">
            <div class="w-16 h-16 mx-auto mb-4 rounded-full bg-red-50 flex items-center justify-center">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" class="w-8 h-8 stroke-red-500">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z" />
                </svg>
            </div>
            <h1 class="text-xl font-bold text-gray-900 mb-2">Mesa ocupada</h1>
            <p class="text-sm text-gray-500 mb-1">
                <strong class="text-gray-700">{{ $table->name }}</strong> já está sendo usada por outro dispositivo.
            </p>
            <p class="text-sm text-gray-400">
                Somente o dispositivo que abriu a mesa pode fazer pedidos.
            </p>
        </div>

        <p class="text-xs text-gray-400 mt-6">
            {{ $table->company->name }} &middot; Powered by Comere
        </p>
    </div>

</body>
</html>
