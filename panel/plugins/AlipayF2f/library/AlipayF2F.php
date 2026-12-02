<?php
namespace Plugin\AlipayF2f\library;

use Illuminate\Support\Facades\Http;

class AlipayF2F
{
    private $appId;
    private $privateKey;
    private $alipayPublicKey;
    private $signType = 'RSA2';
    public $bizContent;
    public $method;
    public $notifyUrl;
    public $response;

    public function __construct()
    {
    }

    public function verify($data): bool
    {
        if (is_string($data)) {
            parse_str($data, $data);
        }
        $sign = $data['sign'] ?? null;
        if (!is_string($sign) || ($signature = base64_decode($sign, true)) === false) {
            return false;
        }
        unset($data['sign'], $data['sign_type']);
        foreach ($data as $value) {
            if (!is_scalar($value)) {
                return false;
            }
        }

        $key = trim((string) $this->alipayPublicKey);
        if (!str_starts_with($key, '-----BEGIN ')) {
            $key = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(preg_replace('/\s+/', '', $key), 64, "\n")
                . "-----END PUBLIC KEY-----";
        }
        $publicKey = openssl_pkey_get_public($key);
        return $publicKey !== false
            && openssl_verify($this->buildQuery($data), $signature, $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    public function setBizContent($bizContent = [])
    {
        $this->bizContent = json_encode($bizContent);
    }

    public function setMethod($method)
    {
        $this->method = $method;
    }

    public function setAppId($appId)
    {
        $this->appId = $appId;
    }

    public function setPrivateKey($privateKey)
    {
        $this->privateKey = $privateKey;
    }

    public function setAlipayPublicKey($alipayPublicKey)
    {
        $this->alipayPublicKey = $alipayPublicKey;
    }

    public function setNotifyUrl($url)
    {
        $this->notifyUrl = $url;
    }

    public function send()
    {
        $response = Http::withoutRedirecting()->connectTimeout(5)->timeout(15)
            ->get('https://openapi.alipay.com/gateway.do', $this->buildParam())->json();
        $resKey = str_replace('.', '_', $this->method) . '_response';
        if (!isset($response[$resKey]))
            throw new \Exception('从支付宝请求失败');
        $response = $response[$resKey];
        if ($response['msg'] !== 'Success')
            throw new \Exception($response['sub_msg']);
        $this->response = $response;
    }

    public function getQrCodeUrl()
    {
        $response = $this->response;
        if (!isset($response['qr_code']))
            throw new \Exception('获取付款二维码失败');
        return $response['qr_code'];
    }

    public function getResponse()
    {
        return $this->response;
    }

    public function buildParam(): array
    {
        $params = [
            'app_id' => $this->appId,
            'method' => $this->method,
            'charset' => 'UTF-8',
            'sign_type' => $this->signType,
            'timestamp' => date('Y-m-d H:i:s'),
            'biz_content' => $this->bizContent,
            'version' => '1.0',
            '_input_charset' => 'UTF-8'
        ];
        if ($this->notifyUrl)
            $params['notify_url'] = $this->notifyUrl;
        ksort($params);
        $params['sign'] = $this->buildSign($this->buildQuery($params));
        return $params;
    }

    public function buildQuery($query)
    {
        if (!$query) {
            throw new \Exception('参数构造错误');
        }
        //将要 参数 排序
        ksort($query);

        //重新组装参数
        $params = array();
        foreach ($query as $key => $value) {
            $params[] = $key . '=' . $value;
        }
        $data = implode('&', $params);
        return $data;
    }

    private function buildSign(string $signData): string
    {
        $key = trim((string) $this->privateKey);
        $privateKey = openssl_pkey_get_private($key);
        if ($privateKey === false && !str_starts_with($key, '-----BEGIN ')) {
            $wrapped = chunk_split(preg_replace('/\s+/', '', $key), 64, "\n");
            foreach (['PRIVATE KEY', 'RSA PRIVATE KEY'] as $label) {
                $privateKey = openssl_pkey_get_private("-----BEGIN {$label}-----\n{$wrapped}-----END {$label}-----");
                if ($privateKey !== false) {
                    break;
                }
            }
        }
        if ($privateKey === false || !openssl_sign($signData, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Payment signing key is invalid');
        }
        return base64_encode($signature);
    }
}
