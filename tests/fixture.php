<?php
declare(strict_types=1);

namespace Stapleport\Presta;

use RuntimeException;

PHP_SAPI === 'cli' or exit;

const DUE = 1000000000000000000;
const TREASURY = '0x1111111111111111111111111111111111111111';
const WALLET = '0x2222222222222222222222222222222222222222';

function verify(bool $ok, string $case): void
{
    if (!$ok) {
        throw new RuntimeException($case);
    }
}

function rejected(callable $action): void
{
    try {
        $action();
    } catch (RuntimeException $error) {
        return;
    }
    throw new RuntimeException('Expected rejection');
}

function time(): int
{
    return \time()+($GLOBALS['clockOffset'] ?? 0);
}

function prepareOrder(bool $test, int $id): void
{
    global $order, $failure, $rpc, $height, $hook;
    $GLOBALS['clockOffset'] = 0;
    $GLOBALS['snapshotWallet'] = WALLET;
    $failure = '';
    $rpc = 0;
    $height = '0x1';
    $hook = null;
    $order = [
        'id'=>'test'.$id, 'kind'=>'order', 'chain_id'=>$test ? 78756 : 56, 'treasury'=>TREASURY,
        'path'=>'0x'.str_repeat('3', 64), 'wallet_address'=>WALLET,
        'token'=>['address'=>$test ? '0x'.str_repeat('0', 40) : '0x55d398326f99059ff775485246999027b3197955',
            'decimals'=>18, 'is_native'=>$test],
        'expect_amount'=>(string) DUE, 'received_base'=>'0', 'live_received'=>'0', 'status'=>'pending',
        'created_at'=>['ms'=>(time()-10)*1000], 'expires_at'=>['ms'=>(time()+120)*1000],
    ];
}

function curl_init(string $url): object
{
    return (object) compact('url');
}

function curl_setopt_array(object $handle, array $options): void
{
    $handle->write = $options[CURLOPT_WRITEFUNCTION];
}

function curl_setopt(object $handle, int $option, string $body): void
{
    $handle->body = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
}

function curl_getinfo(): int
{
    return 200;
}

function curl_exec(object $handle): bool
{
    global $order, $rpc, $height, $failure, $hook;
    $test = $order['chain_id'] === 78756;
    $reply = ['success'=>true];
    if (str_contains($handle->url, '/v1/')) {
        if ($failure === 'api') {
            return false;
        }
        if (str_contains($handle->url, '/chains?')) {
            $reply['chains'] = [['chain_id'=>$order['chain_id'], 'source'=>'builtin', 'status'=>'active',
                'contracts'=>['Imputations'=>$test ? '0xc8e7104416d30bd58782d373ec59b4d4066fc8f1' :
                    '0x16c171e909c29d86267150f004bdd26a6b0d2743']]];
        } else {
            if (isset($handle->body)) {
                $order['wallet_address'] = $GLOBALS['snapshotWallet'];
                verify($handle->body['treasury'] === $order['treasury'] && $handle->body['chain_id'] === $order['chain_id'], 'order binding');
                $order['channel'] = $handle->body['channel'];
            } elseif ($hook) {
                $hook();
            }
            $reply['order'] = $order;
        }
    } else {
        if ($failure === 'rpc' || ($failure === 'block' && count($handle->body) === 1)) {
            return false;
        }
        if (count($handle->body) === 3 && isset($GLOBALS['onNewChannel'])) {
            $new = $GLOBALS['onNewChannel'];
            unset($GLOBALS['onNewChannel']);
            $new();
        }
        $reply = [];
        $hex = dechex($rpc);
        $words = static fn(...$words) => '0x'.implode('', array_map(static fn($v) => str_pad($v, 64, '0', STR_PAD_LEFT), $words));
        foreach ($handle->body as $call) {
            $params = $call['params'];
            $result = match ($call['method']) {
                'eth_chainId'=>'0x'.dechex($order['chain_id']),
                'web3_sha3'=>$order['path'],
                'eth_getBlockByNumber'=>['number'=>$params[0]==='finalized' ? $height : $params[0],
                    'hash'=>'0x'.str_repeat('4', 64), 'timestamp'=>'0x'.dechex(time())],
                'eth_getCode'=>'0x01',
                'eth_call'=>match (substr($params[0]['data'], 0, 10)) {
                    '0xe51a9fea'=>$words('1'),
                    '0xe79bd9dd'=>$words(substr($GLOBALS['snapshotWallet'], 2)),
                    '0x313ce567'=>$words('12'),
                    '0x25b9516b'=>$words('20','1','20','40',$hex,'1',substr($order['path'],2),
                        substr($order['token']['address'],2),substr($GLOBALS['snapshotWallet'],2),$hex,'0',$hex),
                },
            };
            $reply[] = ['jsonrpc'=>'2.0', 'id'=>$call['id'], 'result'=>$result];
        }
    }
    ($handle->write)($handle, json_encode($reply, JSON_THROW_ON_ERROR));
    return true;
}

function expectState(array $view, string $state): void
{
    verify($view['state'] === $state, $view['state'].' instead of '.$state);
    verify($view['invoice']['address'] === ($state === 'pending' ? WALLET : null), 'payment address');
}

function exercise(callable $read, string $case, bool $test): void
{
    global $order, $rpc, $failure, $height;
    expectState($read(), 'pending');
    $height = '0x2';
    if (in_array($case, ['rpc','api','block'], true)) {
        $failure = $case;
        $rpc = $case === 'rpc' ? 0 : 1;
        $order['live_received'] = $case === 'rpc' ? '1' : '0';
        rejected($read);
        $failure = '';
    } elseif ($case === 'partial' || $case === 'expired') {
        $rpc = 1;
        expectState($read(), 'confirming');
    } elseif ($case === 'funded') {
        $order['status'] = 'funded';
        expectState($read(), 'confirming');
        $order['status'] = 'pending';
    } elseif ($case === 'excess') {
        $order['live_received'] = (string) (DUE + 1);
        expectState($read(), 'review');
        return;
    }
    $rpc = 0;
    $order['live_received'] = '0';
    expectState($read(), 'confirming');
    if ($case === 'expired') {
        $GLOBALS['clockOffset'] = 130;
        $order['status'] = 'expired';
        expectState($read(), 'review');
        return;
    }
    $order['live_received'] = (string) DUE;
    expectState($read(), 'confirming');
    $rpc = DUE;
    expectState($read(), $test ? 'test_paid' : 'paid');
    expectState($read(), $test ? 'test_paid' : 'paid');
}
