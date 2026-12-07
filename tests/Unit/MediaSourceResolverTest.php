<?php

declare(strict_types=1);
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlFactoryInterface;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\EasyHandle;
use GuzzleHttp\RequestOptions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Nvl\Media\Contracts\MediaHostResolver;
use Nvl\Media\Exceptions\FileUnacceptableForCollection;
use Nvl\Media\Exceptions\MediaUploadException;
use Nvl\Media\Services\MediaDiskGateway;
use Nvl\Media\Services\MediaSourceResolver;
use Nvl\Media\Services\MediaTemporaryFileRegistry;
use Nvl\Media\Tests\Fixtures\RequestMediaSource;
use Nvl\Support\Logging\PackageLogger;

beforeEach(function () {
    config(['nvl-media.sources.remote.enabled' => true]);
    config(['nvl-media.sources.remote.verify_connected_ip' => false]);
    $this->resolver = app(MediaSourceResolver::class);
});
/* =================================================================
 * fromBase64
 * ================================================================= */
describe('fromBase64', function () {
    it('creates UploadedFile from valid base64 data', function () {
        $data = base64_encode('hello world');
        $file = $this->resolver->fromBase64($data);
        expect($file)->toBeInstanceOf(UploadedFile::class);
        expect(file_get_contents($file->getRealPath()))->toBe('hello world');
    });
    it('throws on invalid base64', function () {
        expect(fn () => $this->resolver->fromBase64('not-valid-base64!!!'))->toThrow(MediaUploadException::class, 'Invalid base64 data');
    });
    it('preflights decoded base64 size before creating a temporary file', function () {
        config(['nvl-media.max_file_size' => 4]);
        $registry = app(MediaTemporaryFileRegistry::class);
        expect(fn () => $this->resolver->fromBase64(base64_encode('12345')))->toThrow(MediaUploadException::class, 'exceeds the maximum allowed size');
        expect($registry->count())->toBe(0);
    });
    it('validates MIME types when provided', function () {
        $textData = base64_encode('just plain text');
        expect(fn () => $this->resolver->fromBase64($textData, 'image/jpeg'))->toThrow(FileUnacceptableForCollection::class);
        expect(app(MediaTemporaryFileRegistry::class)->count())->toBe(0);
    });
    it('generates filename with extension from MIME', function () {
        $data = base64_encode('plain text content');
        $file = $this->resolver->fromBase64($data);
        expect($file->getClientOriginalName())->toContain('media-');
    });
});
/* =================================================================
 * fromString
 * ================================================================= */
describe('fromString', function () {
    it('creates text/plain UploadedFile', function () {
        $file = $this->resolver->fromString('hello world');
        expect($file)->toBeInstanceOf(UploadedFile::class);
        expect($file->getClientOriginalName())->toBe('text.txt');
        expect($file->getClientMimeType())->toBe('text/plain');
        expect(file_get_contents($file->getRealPath()))->toBe('hello world');
    });
    it('handles empty string', function () {
        $file = $this->resolver->fromString('');
        expect($file)->toBeInstanceOf(UploadedFile::class);
    });
});
/* =================================================================
 * fromDisk
 * ================================================================= */
describe('fromDisk', function () {
    it('reads file from disk into UploadedFile', function () {
        Storage::fake('local');
        Storage::disk('local')->put('test/file.txt', 'disk content');
        $file = $this->resolver->fromDisk('test/file.txt', 'local');
        expect($file)->toBeInstanceOf(UploadedFile::class);
        expect($file->getClientOriginalName())->toBe('file.txt');
        expect(file_get_contents($file->getRealPath()))->toBe('disk content');
    });
    it('throws when file not found on disk', function () {
        Storage::fake('local');
        expect(fn () => $this->resolver->fromDisk('nonexistent.txt', 'local'))->toThrow(MediaUploadException::class, 'not found on disk');
    });
    it('streams disk imports through the configured byte bound and releases failures', function () {
        Storage::fake('local');
        Storage::disk('local')->put('too-large.txt', '12345');
        config(['nvl-media.max_file_size' => 4]);
        expect(fn () => $this->resolver->fromDisk('too-large.txt', 'local'))->toThrow(MediaUploadException::class, 'exceeds the maximum allowed size');
        expect(app(MediaTemporaryFileRegistry::class)->count())->toBe(0);
    });
});
/* =================================================================
 * fromRequest
 * ================================================================= */
describe('fromRequest', function () {
    it('extracts an UploadedFile from an explicit request', function () {
        $uploadedFile = UploadedFile::fake()->image('avatar.jpg');
        $request = Request::create('/media', 'POST', files: ['avatar' => $uploadedFile]);
        $file = RequestMediaSource::fromRequest($request, 'avatar');
        expect($file)->toBe($uploadedFile);
    });
    it('throws when request key is missing', function () {
        $request = Request::create('/media', 'POST');
        expect(fn () => RequestMediaSource::fromRequest($request, 'nonexistent'))->toThrow(MediaUploadException::class, 'No file found in request');
    });
});
/* =================================================================
 * fromUrl — SSRF validation
 * ================================================================= */
describe('fromUrl SSRF validation', function () {
    it('rejects private IP addresses', function () {
        expect(fn () => $this->resolver->fromUrl('http://192.168.1.1/file.jpg'))->toThrow(MediaUploadException::class, 'private or reserved');
    });
    it('rejects localhost', function () {
        expect(fn () => $this->resolver->fromUrl('http://127.0.0.1/file.jpg'))->toThrow(MediaUploadException::class, 'private or reserved');
    });
    it('rejects reserved IPv6 addresses', function () {
        expect(fn () => $this->resolver->fromUrl('http://[::1]/file.jpg'))->toThrow(MediaUploadException::class, 'private or reserved');
    });
    it('rejects non-http schemes', function () {
        expect(fn () => $this->resolver->fromUrl('ftp://example.com/file.jpg'))->toThrow(MediaUploadException::class, 'not allowed');
    });
    it('rejects invalid URLs', function () {
        expect(fn () => $this->resolver->fromUrl('not-a-url'))->toThrow(MediaUploadException::class, 'Invalid URL');
    });
    it('rejects credentials embedded in remote URLs', function () {
        expect(fn () => $this->resolver->fromUrl('https://user:secret@93.184.216.34/file.jpg'))->toThrow(MediaUploadException::class, 'Credentials are not allowed');
    });
    it('rejects ports outside the explicit remote allowlist', function () {
        expect(fn () => $this->resolver->fromUrl('https://93.184.216.34:8443/file.jpg'))->toThrow(MediaUploadException::class, 'port [8443] is not allowed');
    });
    it('validates every resolved address from the injectable DNS boundary', function () {
        $resolver = new MediaSourceResolver(app(MediaDiskGateway::class), new class implements MediaHostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34', '127.0.0.1'];
            }
        }, app(MediaTemporaryFileRegistry::class), app(PackageLogger::class));
        expect(fn () => $resolver->fromUrl('https://uploads.example.test/file.jpg'))->toThrow(MediaUploadException::class, 'private or reserved');
    });
    it('downloads from valid URL with Http::fake', function () {
        Http::fake(['https://93.184.216.34/photo.jpg' => Http::response('fake-image-content', 200)]);
        $file = $this->resolver->fromUrl('https://93.184.216.34/photo.jpg');
        expect($file)->toBeInstanceOf(UploadedFile::class);
        expect($file->getClientOriginalName())->toBe('photo.jpg');
        expect(file_get_contents($file->getRealPath()))->toBe('fake-image-content');
    });
    it('fails closed when the transport cannot attest its connected IP', function () {
        config(['nvl-media.sources.remote.verify_connected_ip' => true]);
        Http::fake(['https://93.184.216.34/photo.jpg' => Http::response('fake-image-content', 200)]);
        expect(fn () => $this->resolver->fromUrl('https://93.184.216.34/photo.jpg'))->toThrow(MediaUploadException::class, 'could not attest its connected IP');
        expect(app(MediaTemporaryFileRegistry::class)->count())->toBe(0);
    });
    it('downloads through a safe public redirect chain', function () {
        Http::fake(['https://93.184.216.34/start.jpg' => Http::response('', 302, ['Location' => '/redirected/photo.jpg']), 'https://93.184.216.34/redirected/photo.jpg' => Http::response('redirected-image-content', 200)]);
        $file = $this->resolver->fromUrl('https://93.184.216.34/start.jpg');
        expect($file)->toBeInstanceOf(UploadedFile::class);
        expect($file->getClientOriginalName())->toBe('photo.jpg');
        expect(file_get_contents($file->getRealPath()))->toBe('redirected-image-content');
    });
    it('rejects redirects to private hosts', function () {
        Http::fake(['https://93.184.216.34/start.jpg' => Http::response('', 302, ['Location' => 'http://127.0.0.1/private.jpg'])]);
        expect(fn () => $this->resolver->fromUrl('https://93.184.216.34/start.jpg'))->toThrow(MediaUploadException::class, 'private or reserved');
    });
    it('rejects redirect loops', function () {
        Http::fake(['https://93.184.216.34/loop.jpg' => Http::response('', 302, ['Location' => '/loop.jpg'])]);
        expect(fn () => $this->resolver->fromUrl('https://93.184.216.34/loop.jpg'))->toThrow(MediaUploadException::class, 'Too many redirects');
    });
    it('rejects oversized downloads declared by content length', function () {
        config(['nvl-media.max_file_size' => 4]);
        Http::fake(['https://93.184.216.34/too-large.jpg' => Http::response('body', 200, ['Content-Length' => '5'])]);
        expect(fn () => $this->resolver->fromUrl('https://93.184.216.34/too-large.jpg'))->toThrow(MediaUploadException::class, 'exceeds the maximum allowed size');
    });
    it('rejects streamed bodies that exceed the max file size', function () {
        config(['nvl-media.max_file_size' => 4]);
        Http::fake(['https://93.184.216.34/stream-too-large.jpg' => Http::response('12345', 200)]);
        expect(fn () => $this->resolver->fromUrl('https://93.184.216.34/stream-too-large.jpg'))->toThrow(MediaUploadException::class, 'exceeds the maximum allowed size');
    });
    it('throws on HTTP error response', function () {
        Http::fake(['https://93.184.216.34/missing.jpg' => Http::response('Not Found', 404)]);
        expect(fn () => $this->resolver->fromUrl('https://93.184.216.34/missing.jpg'))->toThrow(MediaUploadException::class, 'Could not download');
    });
    it('keeps signed remote URLs out of public HTTP failure messages', function (): void {
        $url = 'https://93.184.216.34/private.jpg?token=private-download-token';
        Http::fake([$url => Http::response('Not Found', 404)]);

        try {
            $this->resolver->fromUrl($url);
            $this->fail('The HTTP failure must reject the download.');
        } catch (MediaUploadException $exception) {
            expect($exception->getMessage())->toContain('Could not download')
                ->not->toContain($url)->not->toContain('private-download-token');
        }

    });
    it('keeps transport details out of public remote failure messages', function (): void {
        $url = 'https://93.184.216.34/private.jpg?token=private-download-token';
        Http::fake(static fn () => throw new RuntimeException('Internal transport details private-network-secret'));
        try {
            $this->resolver->fromUrl($url);
            $this->fail('The transport failure must reject the download.');
        } catch (MediaUploadException $exception) {
            expect($exception->getMessage())->toBe('Could not download remote media.')
                ->and($exception->getPrevious())->toBeInstanceOf(RuntimeException::class)
                ->and(app(MediaTemporaryFileRegistry::class)->count())->toBe(0);
        }
    });
    it('keeps signed remote URLs out of bounded download failures', function (bool $declaredLength): void {
        $url = 'https://93.184.216.34/private.jpg?token=private-download-token';
        config(['nvl-media.max_file_size' => 4]);
        Http::fake([$url => Http::response('12345', 200, $declaredLength ? ['Content-Length' => '5'] : [])]);

        try {
            $this->resolver->fromUrl($url);
            $this->fail('Oversized downloads must be rejected.');
        } catch (MediaUploadException $exception) {
            expect($exception->getMessage())->toContain('exceeds the maximum allowed size')
                ->not->toContain($url)->not->toContain('private-download-token')
                ->and(app(MediaTemporaryFileRegistry::class)->count())->toBe(0);
        }
    })->with([true, false]);
    it('validates MIME type on downloaded file', function () {
        Http::fake(['https://93.184.216.34/file.txt' => Http::response('plain text', 200)]);
        expect(fn () => $this->resolver->fromUrl('https://93.184.216.34/file.txt', 'image/jpeg'))->toThrow(FileUnacceptableForCollection::class);
    });
});

it('rejects shared and IPv6 translation networks before remote transport', function (string $address): void {
    config(['nvl-media.sources.remote.enabled' => true]);
    Http::fake();
    $host = str_contains($address, ':') ? '['.$address.']' : $address;

    expect(fn () => $this->resolver->fromUrl('https://'.$host.'/asset.jpg'))
        ->toThrow(MediaUploadException::class, 'private or reserved');
    Http::assertNothingSent();
    expect(app(MediaTemporaryFileRegistry::class)->count())->toBe(0);
})->with([
    'carrier-grade NAT' => '100.100.100.200',
    'carrier-grade NAT lower bound' => '100.64.0.0',
    'carrier-grade NAT upper bound' => '100.127.255.255',
    'NAT64 loopback' => '64:ff9b::7f00:1',
    'local NAT64' => '64:ff9b:1::7f00:1',
    '6to4 loopback' => '2002:7f00:1::',
    'Teredo' => '2001:0:4136:e378:8000:63bf:3fff:fdd2',
    'mapped IPv4 loopback' => '::ffff:127.0.0.1',
]);

it('uses the pinned curl transport and bounds its response sink before buffering', function (array $chunks, string $failure, string $retained): void {
    config(['nvl-media.max_file_size' => 4]);
    $factory = new class($chunks) implements CurlFactoryInterface
    {
        private readonly CurlFactory $factory;

        public bool $created = false;

        public ?EasyHandle $easy = null;

        public string $retained = '';

        public function __construct(private readonly array $chunks)
        {
            $this->factory = new CurlFactory(0);
        }

        public function create(object $request, array $options): EasyHandle
        {
            $this->created = true;
            expect($options['curl'][CURLOPT_RESOLVE])->toBe(['93.184.216.34:443:93.184.216.34'])
                ->and($options['curl'][CURLOPT_FRESH_CONNECT])->toBeTrue()
                ->and($options['curl'][CURLOPT_FORBID_REUSE])->toBeTrue()
                ->and($options['proxy'])->toBe('')
                ->and($options['allow_redirects'])->toBeFalse()
                ->and($options['verify'])->toBeTrue();
            if (defined(RequestOptions::class.'::PROTOCOLS')) {
                expect($options['protocols'])->toBe(['http', 'https'])
                    ->and($options['curl'])->not->toHaveKey(CURLOPT_PROTOCOLS);
            } else {
                expect($options['curl'][CURLOPT_PROTOCOLS])->toBe(CURLPROTO_HTTP | CURLPROTO_HTTPS);
            }
            $this->easy = $this->factory->create($request, $options);
            foreach ($this->chunks as $chunk) {
                $this->easy->sink->write($chunk);
                $this->retained .= $chunk;
            }

            throw new RuntimeException('curl boundary reached');
        }

        public function release(EasyHandle $easy): void
        {
            $this->factory->release($easy);
        }
    };
    app()->instance(CurlHandler::class, new CurlHandler(['handle_factory' => $factory]));
    app()->forgetInstance(MediaSourceResolver::class);
    Http::globalMiddleware(static fn (callable $handler): Closure => static function (object $request, array $options) use ($handler): mixed {
        if ($options['stream'] ?? false) {
            throw new RuntimeException('unsafe streaming transport selected');
        }

        return $handler($request, $options);
    });

    try {
        app(MediaSourceResolver::class)->fromUrl('https://93.184.216.34/file.txt');
        $this->fail('The transport boundary must reject this response.');
    } catch (MediaUploadException $exception) {
        if ($failure === 'curl boundary reached') {
            expect($exception->getMessage())->toBe('Could not download remote media.')
                ->and($exception->getPrevious()?->getMessage())->toBe($failure);
        } else {
            expect($exception->getMessage())->toContain($failure);
        }
    }
    expect($factory->created)->toBeTrue()
        ->and(app(MediaTemporaryFileRegistry::class)->count())->toBe(0);
    expect($factory->retained)->toBe($retained);
    $factory->release($factory->easy);
})->with([
    'bounded curl response' => [['12', '34'], 'curl boundary reached', '1234'],
    'oversized curl response' => [['1234', '5'], 'exceeds the maximum allowed size', '1234'],
]);
