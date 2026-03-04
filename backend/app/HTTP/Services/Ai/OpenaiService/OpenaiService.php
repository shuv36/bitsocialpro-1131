<?php

namespace BitApps\SocialPro\HTTP\Services\Ai\OpenaiService;

use BitApps\Social\Model\Account;
use BitApps\Social\Utils\Hash;
use BitApps\SocialPro\Deps\BitApps\WPKit\Helpers\JSON;
use BitApps\SocialPro\Deps\BitApps\WPKit\Http\Client\HttpClient;
use Exception;

class OpenaiService
{
    private const CHAT_COMPLETION_URL = 'https://api.openai.com/v1/chat/completions';

    private const IMAGE_GENERATION_URL = 'https://api.openai.com/v1/images/generations';

    private $httpClient;

    private $apiKey;

    public function __construct()
    {
        $this->httpClient = new HttpClient();
        $this->loadApiKey();
    }

    /**
     * Check if the service is properly configured.
     *
     * @return bool
     */
    public function isConfigured(): bool
    {
        return !empty($this->apiKey);
    }

    /**
     * Generate text content using OpenAI chat completion.
     *
     * @param string $prompt The prompt/content to process
     * @param string $model  The AI model to use (from AiPromptConfig)
     * @param array  $config Additional configuration options
     *
     * @return array{success: bool, content: string|null, error: string|null}
     */
    public function generateText(string $prompt, string $model, array $config = []): array
    {
        if (!$this->isConfigured()) {
            return $this->errorResponse('OpenAI API key is not configured');
        }

        if (empty($prompt)) {
            return $this->errorResponse('Prompt cannot be empty');
        }

        $temperature = $config['temperature'] ?? 1.0;

        $requestBody = [
            'model'    => $model,
            'messages' => [
                [
                    'role'    => 'user',
                    'content' => $prompt,
                ],
            ],
            'temperature' => (float) $temperature,
        ];

        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type'  => 'application/json',
        ];

        try {
            $response = $this->httpClient->request(
                self::CHAT_COMPLETION_URL,
                'POST',
                JSON::encode($requestBody),
                $headers
            );

            if (isset($response->error)) {
                $errorMessage = $response->error->message ?? 'Unknown OpenAI API error';

                return $this->errorResponse($errorMessage);
            }

            if (isset($response->choices[0]->message->content)) {
                $generatedContent = trim($response->choices[0]->message->content);

                return $this->successResponse($generatedContent);
            }

            return $this->errorResponse('Invalid response from OpenAI API');
        } catch (Exception $e) {
            return $this->errorResponse('OpenAI API request failed: ' . $e->getMessage());
        }
    }

    /**
     * Generate image content using OpenAI DALL-E.
     *
     * @param string $prompt The prompt/content to generate image from
     * @param string $model  The AI model to use (dall-e-2 or dall-e-3)
     * @param array  $config Additional configuration options (size, quality, n, etc.)
     *
     * @return array{success: bool, content: string|null, error: string|null}
     */
    public function generateImage(string $prompt, string $model, array $config = []): array
    {
        if (!$this->isConfigured()) {
            return $this->errorResponse('OpenAI API key is not configured');
        }

        if (empty($prompt)) {
            return $this->errorResponse('Prompt cannot be empty');
        }

        // Default configuration
        $size = $config['imageSize'] ?? '1024x1024';
        $quality = $config['quality'] ?? 'standard';
        $style = $config['style'] ?? 'vivid';
        $n = $config['n'] ?? 1;
        $responseFormat = $config['response_format'] ?? 'url';

        // Validate size based on model
        if ($model === 'dall-e-2') {
            $validSizes = ['256x256', '512x512', '1024x1024'];
            if (!\in_array($size, $validSizes, true)) {
                $size = '1024x1024';
            }
            // dall-e-2 doesn't support quality or style parameters
            $quality = null;
            $style = null;
        } elseif ($model === 'dall-e-3') {
            $validSizes = ['1024x1024', '1792x1024', '1024x1792'];
            if (!\in_array($size, $validSizes, true)) {
                $size = '1024x1024';
            }
            $validQualities = ['standard', 'hd'];
            if (!\in_array($quality, $validQualities, true)) {
                $quality = 'standard';
            }
            $validStyles = ['vivid', 'natural'];
            if (!\in_array($style, $validStyles, true)) {
                $style = 'vivid';
            }
            // dall-e-3 only supports n=1
            $n = 1;
        }

        $requestBody = [
            'model'  => $model,
            'prompt' => $prompt,
            'size'   => $size,
            'n'      => (int) $n,
        ];

        // Add quality only for dall-e-3
        if ($model === 'dall-e-3' && $quality) {
            $requestBody['quality'] = $quality;
        }

        // Add style only for dall-e-3
        if ($model === 'dall-e-3' && $style) {
            $requestBody['style'] = $style;
        }

        // Add response_format if specified
        if ($responseFormat) {
            $requestBody['response_format'] = $responseFormat;
        }

        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type'  => 'application/json',
        ];

        try {
            $response = $this->httpClient->request(
                self::IMAGE_GENERATION_URL,
                'POST',
                JSON::encode($requestBody),
                $headers
            );

            if (isset($response->error)) {
                $errorMessage = $response->error->message ?? 'Unknown OpenAI API error';

                return $this->errorResponse($errorMessage);
            }

            // Extract image URL from response
            if (isset($response->data[0]->url)) {
                $imageUrl = $response->data[0]->url;

                return $this->successResponse($imageUrl);
            }

            return $this->errorResponse('Invalid response from OpenAI API');
        } catch (Exception $e) {
            return $this->errorResponse('OpenAI API request failed: ' . $e->getMessage());
        }
    }

    /**
     * Load API key from account.
     *
     * @return void
     */
    private function loadApiKey(): void
    {
        $account = Account::where('platform', 'openai')
            ->where('account_type', Account::accountType['AI_PLATFORM'])
            ->where('status', Account::ACCOUNT_STATUS['active'])
            ->first();

        if ($account && isset($account->details->key)) {
            try {
                $this->apiKey = Hash::decrypt($account->details->key);
            } catch (Exception $e) {
                $this->apiKey = null;
            }
        }
    }

    /**
     * Create error response.
     *
     * @param string $message Error message
     *
     * @return array
     */
    private function errorResponse(string $message): array
    {
        return [
            'success' => false,
            'content' => null,
            'error'   => $message,
        ];
    }

    /**
     * Create success response.
     *
     * @param string $content Generated content
     *
     * @return array
     */
    private function successResponse(string $content): array
    {
        return [
            'success' => true,
            'content' => $content,
            'error'   => null,
        ];
    }
}
