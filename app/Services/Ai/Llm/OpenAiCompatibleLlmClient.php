<?php

namespace App\Services\Ai\Llm;

use App\Support\HttpsEndpoint;
use Illuminate\Http\Client\Response;

/**
 * LlmClient untuk API Chat Completions kompatibel OpenAI (target utama Groq; juga DeepSeek dan
 * penyedia lain dengan format yang sama). Dipilih lewat LLM_PROVIDER=openai_compat.
 *
 * Tanggung jawab terpisah: pemetaan pesan/tool (PemetaPesanOpenAi), pengiriman + retry
 * (PengirimPermintaanOpenAi), penguraian respons (PenguraiResponsOpenAi), ringkasan galat aman
 * (RingkasanGalatOpenAi). Kelas ini hanya memegang konfigurasi dan memilih model chat/vision.
 *
 * Keamanan (D2, D5):
 * - URL hanya dari config (LLM_BASE_URL, TANPA default): wajib https, tanpa userinfo/query; path tetap
 *   {base_url}/chat/completions; redirect tidak diikuti. Config tidak valid -> LlmException::notConfigured()
 *   tanpa mengirim permintaan.
 * - Kunci hanya di header Authorization: Bearer. LlmException tidak memuat kunci, header, isi pesan,
 *   maupun body respons penyedia (hanya kategori + status HTTP + ringkasan tersaring).
 * - Hanya parameter umum yang dikirim (model, messages, max_tokens, tools); tanpa parameter khusus vendor.
 */
class OpenAiCompatibleLlmClient implements LlmClient, SupportsVision
{
    public const PATH = '/chat/completions';

    public const MODEL_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,127}$/';

    private readonly ?string $baseUrl;

    private readonly ?string $apiKey;

    private readonly ?string $model;

    private readonly ?string $visionModel;

    private readonly int $maxTokens;

    private readonly int $visionMaxTokens;

    private readonly int $visionMaxBase64Bytes;

    private readonly PengirimPermintaanOpenAi $pengirim;

    public function __construct(
        KoneksiOpenAi $koneksi,
        BatasTokenOpenAi $batas = new BatasTokenOpenAi,
        BatasWaktuPermintaanLlm $batasWaktu = new BatasWaktuPermintaanLlm,
        KebijakanUlangLlm $kebijakanUlang = new KebijakanUlangLlm,
    ) {
        $this->baseUrl = $koneksi->baseUrl;
        $this->apiKey = $koneksi->apiKey;
        $this->model = $koneksi->model;
        $this->visionModel = $koneksi->visionModel;
        $this->maxTokens = $batas->maxTokens;
        $this->visionMaxTokens = $batas->visionMaxTokens;
        $this->visionMaxBase64Bytes = $batas->visionMaxBase64Bytes;
        $this->pengirim = new PengirimPermintaanOpenAi($koneksi, $batasWaktu, $kebijakanUlang);
    }

    public static function fromConfig(): self
    {
        $c = (array) config('ai.openai_compat');

        return new self(
            KoneksiOpenAi::dariConfig($c),
            BatasTokenOpenAi::dariConfig($c),
            BatasWaktuPermintaanLlm::dariConfig($c, (int) config('ai.agent.time_budget_seconds', 25)),
            KebijakanUlangLlm::dariConfig($c),
        );
    }

    public function modelName(): string
    {
        return $this->model !== null && preg_match(self::MODEL_PATTERN, $this->model) === 1 ? $this->model : 'openai_compat';
    }

    public function supportsVision(): bool
    {
        return $this->visionModel !== null && preg_match(self::MODEL_PATTERN, $this->visionModel) === 1;
    }

    public function visionModelName(): ?string
    {
        return $this->supportsVision() ? $this->visionModel : null;
    }

    /** True bila base_url https sah, kunci dan model terisi (tanpa memanggil jaringan). */
    public function isConfigured(?string $model = null): bool
    {
        $model ??= $this->model;

        return HttpsEndpoint::valid($this->baseUrl)
            && $this->apiKey !== null && $this->apiKey !== ''
            && $model !== null && preg_match(self::MODEL_PATTERN, $model) === 1;
    }

    public function chat(array $messages, array $tools, array $options = []): LlmResponse
    {
        if (! $this->isConfigured()) {
            throw LlmException::notConfigured();
        }

        $system = isset($options['system']) && is_string($options['system']) ? $options['system'] : null;

        $body = [
            'model' => (string) $this->model,
            'messages' => PemetaPesanOpenAi::pesan($messages, $system),
            'max_tokens' => max(1, (int) ($options['max_tokens'] ?? $this->maxTokens)),
        ];

        if ($tools !== []) {
            $body['tools'] = PemetaPesanOpenAi::tool($tools);
        }

        return PenguraiResponsOpenAi::urai($this->pengirim->kirim($body, $options), (string) $this->model);
    }

    public function readImages(array $images, string $instruction, array $options = []): LlmResponse
    {
        if (! $this->supportsVision()) {
            throw LlmException::visionUnsupported();
        }

        if (! $this->isConfigured($this->visionModel)) {
            throw LlmException::notConfigured();
        }

        $allowed = (array) config('ai.input.photo_mimes', ['image/jpeg', 'image/png', 'image/webp']);
        // Satu gambar per pesan (AiChatHandler hanya mengirim satu); membatasi biaya token gambar (~2100/gambar).
        // Batas penyedia "maks 3 gambar per permintaan" dan batas base64 BELUM TERVERIFIKASI untuk model Preview;
        // dengan satu gambar kita tetap di bawah batas mana pun yang terdokumentasi.
        $images = array_slice(array_values($images), 0, 1);
        $parts = [['type' => 'text', 'text' => 'Baca gambar terlampir sesuai instruksi sistem.']];

        foreach ($images as $image) {
            $mime = is_array($image) ? (string) ($image['media_type'] ?? '') : '';
            $data = is_array($image) ? (string) ($image['data'] ?? '') : '';

            if (! in_array($mime, $allowed, true) || $data === '' || preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $data) !== 1) {
                throw LlmException::visionFailed();
            }

            if (strlen($data) > $this->visionMaxBase64Bytes) {
                throw LlmException::tooLarge('gambar_base64');
            }

            $parts[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:'.$mime.';base64,'.$data]];
        }

        if (count($parts) < 2) {
            throw LlmException::visionFailed();
        }

        $body = [
            'model' => (string) $this->visionModel,
            'messages' => [
                ['role' => 'system', 'content' => $instruction],
                ['role' => 'user', 'content' => $parts],
            ],
            'max_tokens' => max(1, (int) ($options['max_tokens'] ?? $this->visionMaxTokens)),
        ];

        // Jalur gambar TIDAK pernah diulang (429/5xx/koneksi): satu gambar ~2100 token; ulang = kuota TPM habis.
        $response = PenguraiResponsOpenAi::urai($this->pengirim->kirim($body, ['tanpa_ulang' => true] + $options), (string) $this->visionModel);

        // Model vision dipanggil tanpa tool: tool call apa pun dari model vision diabaikan.
        return new LlmResponse(['text' => $response->text, 'stopReason' => $response->stopReason, 'model' => $response->model, 'inputTokens' => $response->inputTokens, 'outputTokens' => $response->outputTokens]);
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    public function convertMessages(array $messages, ?string $system = null): array
    {
        return PemetaPesanOpenAi::pesan($messages, $system);
    }

    /**
     * @param  list<array{name: string, description: string, input_schema: array<string, mixed>}>  $tools
     * @return list<array<string, mixed>>
     */
    public function convertTools(array $tools): array
    {
        return PemetaPesanOpenAi::tool($tools);
    }

    /** @return array{0: array<string, mixed>, 1: bool} */
    public static function decodeArguments(mixed $raw): array
    {
        return PemetaPesanOpenAi::argumen($raw);
    }

    /**
     * @param  list<array<string, mixed>>  $tools  tool format Chat Completions pada permintaan yang gagal
     * @return array{kode?: string, tipe?: string, tool?: string, masalah?: list<string>, jalur?: list<string>, argumen?: array<string, mixed>, batas?: string, coba_lagi?: float}
     */
    public static function infoGalat(Response $response, array $tools = []): array
    {
        return RingkasanGalatOpenAi::info($response, $tools);
    }

    public static function detikCobaLagi(string $pesan): ?float
    {
        return RingkasanGalatOpenAi::detikCobaLagi($pesan);
    }
}
