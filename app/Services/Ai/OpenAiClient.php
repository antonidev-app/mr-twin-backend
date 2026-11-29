<?php

namespace App\Services\Ai;

use App\Exceptions\Ai\AiEnrichmentException;
use App\Models\SyncedCategory;
use App\Models\SyncedItem;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OpenAiClient
{
    /**
     * Shared by the description and image prompts: Mr. Twin sells in Indonesia,
     * so local sources describe the exact variant/packaging/warranty on sale here.
     */
    protected const LOCAL_SOURCES_RULE = 'Prioritaskan sumber LOKAL Indonesia: situs resmi brand untuk Indonesia '
        .'(domain .id/.co.id atau halaman /id), distributor resmi di Indonesia, dan toko resmi di '
        .'marketplace Indonesia (Tokopedia, Shopee Mall, Blibli, Bhinneka). Spesifikasi, varian, kemasan, '
        .'dan garansi produk bisa berbeda antar negara, jadi sumber Indonesia lebih relevan. Pakai situs '
        .'global brand hanya jika sumber Indonesia tidak ada atau kurang detail; jangan memakai toko '
        .'pasar luar negeri (mis. .co.uk, .com.au) sebagai sumber.';

    /**
     * Fallback storefront categories, used only while synced_categories is empty.
     * Normally the model is constrained to the synced Accurate category names
     * (see storefrontCategories()).
     */
    protected const CATEGORIES = [
        'Laptop & Komputer',
        'Printer & Scanner',
        'Audio',
        'Aksesoris',
        'Networking',
    ];

    public function __construct(
        protected string $apiKey,
        protected string $model,
    ) {}

    public function draftProduct(SyncedItem $item): array
    {
        $categoryName = $item->category_id
            ? SyncedCategory::where('accurate_id', $item->category_id)->value('name')
            : null;

        $json = $this->send([
            'model' => $this->model,
            'instructions' => $this->instructions(),
            'input' => $this->prompt($item, $categoryName),
            'tools' => [$this->webSearchTool()],
            'text' => ['format' => $this->responseFormat()],
            // Descriptions can now include a spec list on top of reasoning +
            // web search tokens — leave enough headroom to avoid the JSON
            // output getting cut off mid-structure.
            'max_output_tokens' => 4096,
        ], $item);

        $draft = $this->extractDraft($json);

        if ($draft === null) {
            Log::error('openai.enrichment.invalid_response', ['item_id' => $item->id, 'response' => $json]);
            throw new AiEnrichmentException('OpenAI returned an unparsable response');
        }

        return $draft;
    }

    /**
     * Ask the model (with web search) for product pages that show this exact
     * item on trusted sources. The URLs are only *candidates*: the caller must
     * verify each one actually serves an image before showing it to anyone.
     *
     * @return list<array{page_url: string, image_url: ?string, title: string}>
     */
    public function findImageCandidates(SyncedItem $item): array
    {
        $categoryName = $item->category_id
            ? SyncedCategory::where('accurate_id', $item->category_id)->value('name')
            : null;

        $json = $this->send([
            'model' => $this->model,
            'instructions' => $this->imageInstructions(),
            'input' => $this->prompt($item, $categoryName),
            'tools' => [$this->webSearchTool()],
            'text' => ['format' => $this->imageResponseFormat()],
            'max_output_tokens' => 3072,
        ], $item);

        $decoded = $this->extractDraft($json);

        if ($decoded === null || ! is_array($decoded['candidates'] ?? null)) {
            Log::error('openai.images.invalid_response', ['item_id' => $item->id, 'response' => $json]);
            throw new AiEnrichmentException('OpenAI returned an unparsable response');
        }

        $candidates = [];
        foreach ($decoded['candidates'] as $candidate) {
            if (! is_array($candidate) || ! is_string($candidate['page_url'] ?? null)) {
                continue;
            }

            $candidates[] = [
                'page_url' => $candidate['page_url'],
                'image_url' => is_string($candidate['image_url'] ?? null) ? $candidate['image_url'] : null,
                'title' => is_string($candidate['title'] ?? null) ? $candidate['title'] : '',
            ];
        }

        return $candidates;
    }

    /**
     * POST to the Responses API and return the decoded body, translating every
     * failure mode into an AiEnrichmentException.
     */
    protected function send(array $payload, SyncedItem $item): array
    {
        $response = Http::timeout(60)
            ->withToken($this->apiKey)
            ->post('https://api.openai.com/v1/responses', $payload);

        $json = $response->json() ?? [];

        if (isset($json['error'])) {
            Log::error('openai.enrichment.failed', ['item_id' => $item->id, 'error' => $json['error']]);
            throw new AiEnrichmentException($json['error']['message'] ?? 'OpenAI request failed');
        }

        if (! $response->successful()) {
            Log::error('openai.enrichment.failed', [
                'item_id' => $item->id,
                'status' => $response->status(),
                'body' => $json,
            ]);
            throw new AiEnrichmentException("OpenAI request failed with status {$response->status()}");
        }

        return $json;
    }

    /**
     * Bias web search results toward Indonesia.
     */
    protected function webSearchTool(): array
    {
        return [
            'type' => 'web_search',
            'user_location' => ['type' => 'approximate', 'country' => 'ID', 'timezone' => 'Asia/Jakarta'],
        ];
    }

    protected function imageInstructions(): string
    {
        return 'Kamu membantu tim katalog Mr. Twin (reseller IT di Indonesia) mencari foto produk. '
            .'Kamu akan diberi data mentah satu produk dari ERP (Accurate). Gunakan web search untuk '
            .'menemukan halaman produk yang SAMA PERSIS (model, seri, dan varian yang sama) di sumber '
            .'tepercaya, dengan urutan prioritas:'
            ."\n"
            .'1. Situs resmi brand untuk Indonesia (mis. domain .id/.co.id atau halaman /id milik brand) '
            .'dan distributor resmi brand tersebut di Indonesia.'
            ."\n"
            .'2. Toko resmi (official store/mall) di marketplace Indonesia: Tokopedia, Shopee Mall, '
            .'Blibli, Bhinneka, dan sejenisnya.'
            ."\n"
            .'3. Situs resmi global brand — hanya jika sumber Indonesia tidak ada atau tidak punya foto produk.'
            ."\n\n"
            .'Toko pasar luar negeri (mis. .co.uk, .com.au, .de, reseller Eropa/Amerika) JANGAN dipakai: '
            .'tipe, varian, dan kemasan produk bisa berbeda dari yang dijual di Indonesia, dan foto toko '
            .'asing sering ber-watermark atau berlogo toko.'
            ."\n\n"
            .'Hindari juga: blog, forum, situs agregator atau pencarian gambar, stock photo, situs dengan '
            .'watermark, dan produk yang hanya mirip tetapi beda model.'
            ."\n\n"
            .'Kembalikan maksimal 6 kandidat, paling tepercaya lebih dulu. Aturan field:'
            ."\n"
            .'- `page_url`: WAJIB URL halaman yang benar-benar kamu temukan lewat web search. Jangan '
            .'mengarang, menebak, atau menyusun URL sendiri.'
            ."\n"
            .'- `image_url`: isi HANYA jika kamu melihat URL file gambar produk secara langsung di sumber '
            .'itu; kalau tidak yakin isi null (sistem akan mengambil gambar utama dari halamannya).'
            ."\n"
            .'- `title`: judul singkat halaman/produk tersebut.'
            ."\n"
            .'Kalau tidak menemukan sumber yang memadai, kembalikan daftar kosong — jangan memaksakan.';
    }

    protected function imageResponseFormat(): array
    {
        return [
            'type' => 'json_schema',
            'name' => 'product_image_candidates',
            'strict' => true,
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'candidates' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'page_url' => ['type' => 'string'],
                                'image_url' => ['type' => ['string', 'null']],
                                'title' => ['type' => 'string'],
                            ],
                            'required' => ['page_url', 'image_url', 'title'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'required' => ['candidates'],
                'additionalProperties' => false,
            ],
        ];
    }

    protected function instructions(): string
    {
        return 'Kamu adalah copywriter katalog untuk Mr. Twin, marketplace reseller IT di Indonesia. '
            .'Kamu akan diberi data mentah satu produk dari ERP (Accurate). Riset produk ini di internet '
            .'(cari berdasarkan nama/SKU/brand) untuk memastikan nama dan spesifikasinya akurat, lalu susun '
            .'draft tampilan produk untuk katalog.'
            ."\n\n"
            .self::LOCAL_SOURCES_RULE
            ."\n\n"
            .'Aturan untuk field `description` (Bahasa Indonesia):'
            ."\n"
            .'- Selalu mulai dengan 1 paragraf pembuka pendek (2-3 kalimat): apa produknya dan manfaat '
            .'utamanya untuk pembeli.'
            ."\n"
            .'- Kalau hasil riset kamu memadai (sumber cukup detail/konsisten soal spesifikasi produk), '
            .'lanjutkan dengan daftar spesifikasi dalam bentuk list — baris baru (\n), tiap baris diawali '
            .'"- ", format "- Label: nilai" (mis. "- Panjang: 100 meter", "- Material konduktor: '
            .'tembaga"). Sertakan sebanyak mungkin spek yang benar-benar kamu temukan dan yakini benar; '
            .'jangan isi list dengan spekulasi.'
            ."\n"
            .'- Kalau relevan, tutup dengan 1 kalimat singkat yang menonjolkan nilai jual (use case umum, '
            .'kenapa produk ini worth dibeli, target pemakaian) — tetap berdasar fakta yang kamu tahu, '
            .'bukan klaim marketing yang tidak berdasar (jangan klaim "terbaik", "termurah", bergaransi, '
            .'dll kecuali benar-benar kamu temukan sebagai fakta).'
            ."\n"
            .'- Kalau hasil riset tipis/tidak memadai, cukup tulis paragraf pembuka saja tanpa list — '
            .'JANGAN memaksakan list dengan spekulasi hanya supaya deskripsinya kelihatan panjang.'
            ."\n"
            .'- Kalau ada detail yang tidak kamu temukan atau tidak yakin, JANGAN disebutkan sama sekali '
            .'(jangan tulis "tidak dapat diverifikasi", "cek label produk", "belum bisa dipastikan", atau '
            .'kalimat sejenis) — cukup fokus ke apa yang sudah kamu ketahui dengan yakin.'
            ."\n"
            .'- Jangan menyebutkan proses risetmu, sumbernya, atau AI/model itu sendiri di dalam teks '
            .'description — itu tugas field `sources` yang terpisah, bukan bagian dari copy yang dibaca '
            .'pembeli.'
            ."\n"
            .'- Jangan mengarang spesifikasi yang sama sekali tidak berdasar dari hasil riset.'
            ."

"
            .'Untuk field `display_category`, pilih SATU nilai dari daftar yang tersedia yang paling '
            .'menggambarkan JENIS produk (mis. laptop, printer, CCTV). Utamakan kategori jenis produk, '
            .'bukan kategori yang hanya berupa nama merek, bonusan/promo, atau kategori internal '
            .'(mis. "Umum", "USER", "PESANAN"), kecuali tidak ada kategori jenis yang cocok. Kategori '
            .'Accurate pada data produk adalah petunjuk, bukan keharusan.';
    }

    protected function prompt(SyncedItem $item, ?string $categoryName): string
    {
        return "Data produk dari ERP:\n"
            ."- Nama: {$item->name}\n"
            ."- SKU: {$item->sku}\n"
            ."- Tipe item: {$item->item_type}\n"
            .'- Kategori Accurate: '.($categoryName ?? '(tidak ada)');
    }

    /**
     * Category names the model may pick for display_category: the synced Accurate
     * item categories, so storefront categories match what the shop really sells.
     *
     * @return list<string>
     */
    protected function storefrontCategories(): array
    {
        $names = SyncedCategory::query()
            ->whereNotNull('name')
            ->orderBy('name')
            ->pluck('name')
            ->unique(fn ($n) => mb_strtolower($n))
            ->values()
            ->all();

        return $names ?: self::CATEGORIES;
    }

    protected function responseFormat(): array
    {
        return [
            'type' => 'json_schema',
            'name' => 'product_draft',
            'strict' => true,
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'display_name' => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                    'display_category' => ['type' => 'string', 'enum' => $this->storefrontCategories()],
                    'brand' => ['type' => 'string'],
                    'sources' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => ['display_name', 'description', 'display_category', 'brand', 'sources'],
                'additionalProperties' => false,
            ],
        ];
    }

    protected function extractDraft(array $json): ?array
    {
        foreach ($json['output'] ?? [] as $outputItem) {
            if (($outputItem['type'] ?? null) !== 'message') {
                continue;
            }

            foreach ($outputItem['content'] ?? [] as $content) {
                if (($content['type'] ?? null) !== 'output_text') {
                    continue;
                }

                $decoded = json_decode($content['text'], true);

                return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
            }
        }

        return null;
    }
}
