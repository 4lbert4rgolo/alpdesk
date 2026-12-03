<?php

namespace App\Services;

use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Guarda os anexos das tarefas (imagens e PDF) numa pasta privada,
 * fora de public/: só quem pode ver a tarefa consegue abrir os arquivos.
 */
class AnexosTarefa
{
    public const POR_ENVIO = 10;      // arquivos de uma vez

    public const POR_TAREFA = 20;     // arquivos no total em uma tarefa

    public const TAMANHO_KB = 10240;  // 10 MB por arquivo

    /** Regras de validação do campo anexos[] */
    public static function regras(?Task $tarefa = null): array
    {
        $jaTem = $tarefa ? $tarefa->anexos()->count() : 0;
        $restam = max(0, self::POR_TAREFA - $jaTem);

        return [
            'anexos' => ['nullable', 'array', 'max:'.min(self::POR_ENVIO, $restam)],
            // "mimes" confere o conteúdo do arquivo, não só a extensão do nome
            'anexos.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:'.self::TAMANHO_KB],
        ];
    }

    public static function mensagens(): array
    {
        return [
            'anexos.max' => 'Envie no máximo '.self::POR_ENVIO.' arquivos por vez (e até '.self::POR_TAREFA.' por tarefa).',
            'anexos.*.file' => 'Um dos arquivos não pôde ser enviado.',
            'anexos.*.mimes' => 'Os anexos devem ser imagens (JPG, PNG, WEBP) ou PDF.',
            'anexos.*.max' => 'Cada arquivo pode ter no máximo 10 MB.',
            'anexos.*.uploaded' => 'Não foi possível enviar um dos arquivos. Ele pode ser maior que o limite do servidor.',
        ];
    }

    /**
     * @param  array<int, UploadedFile>  $arquivos
     * @return int quantos arquivos foram guardados
     */
    public function salvar(Task $tarefa, array $arquivos, ?User $autor): int
    {
        $guardados = 0;

        foreach ($arquivos as $arquivo) {
            if (! $arquivo instanceof UploadedFile || ! $arquivo->isValid()) {
                continue;
            }

            // Lê tudo o que precisamos ANTES de mover: depois do move() o arquivo temporário deixa de existir
            $dados = [
                'user_id' => $autor?->id,
                'nome_original' => mb_substr($arquivo->getClientOriginalName(), 0, 255),
                'mime' => $arquivo->getMimeType() ?: 'application/octet-stream',
                'tamanho' => (int) $arquivo->getSize(),
            ];

            // Nome aleatório e extensão pelo conteúdo do arquivo (já validado)
            $nome = Str::random(40).'.'.($arquivo->guessExtension() ?: 'bin');

            // move() em vez de store(): o store() depende do "caminho real" (realpath) do arquivo
            // temporário, que em algumas instalações do Windows/Laragon volta vazio e causa
            // "Path must not be empty". É a mesma correção já feita na Central de Ajuda.
            $arquivo->move(Storage::disk('local')->path(TaskAttachment::PASTA), $nome);

            $tarefa->anexos()->create($dados + ['arquivo' => $nome]);

            $guardados++;
        }

        return $guardados;
    }
}
