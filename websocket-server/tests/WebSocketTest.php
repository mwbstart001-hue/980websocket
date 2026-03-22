<?php

declare(strict_types=1);

namespace WebSocketServer\Tests;

use PHPUnit\Framework\TestCase;
use WebSocketServer\Protocol\WebSocketFrame;
use WebSocketServer\Protocol\Handshake;

class WebSocketFrameTest extends TestCase
{
    public function testCreateTextFrame(): void
    {
        $frame = WebSocketFrame::createTextFrame('Hello, World!');
        
        $this->assertTrue($frame->isText());
        $this->assertTrue($frame->isFin());
        $this->assertEquals('Hello, World!', $frame->getPayload());
    }

    public function testCreateBinaryFrame(): void
    {
        $data = random_bytes(100);
        $frame = WebSocketFrame::createBinaryFrame($data);
        
        $this->assertTrue($frame->isBinary());
        $this->assertTrue($frame->isFin());
        $this->assertEquals($data, $frame->getPayload());
    }

    public function testCreateCloseFrame(): void
    {
        $frame = WebSocketFrame::createCloseFrame(1000, 'Normal closure');
        
        $this->assertTrue($frame->isClose());
        $this->assertTrue($frame->isFin());
    }

    public function testCreatePingFrame(): void
    {
        $frame = WebSocketFrame::createPingFrame('ping');
        
        $this->assertTrue($frame->isPing());
        $this->assertTrue($frame->isFin());
    }

    public function testCreatePongFrame(): void
    {
        $frame = WebSocketFrame::createPongFrame('pong');
        
        $this->assertTrue($frame->isPong());
        $this->assertTrue($frame->isFin());
    }

    public function testEncodeDecodeTextFrame(): void
    {
        $original = WebSocketFrame::createTextFrame('Test message');
        $encoded = $original->encode();
        $decoded = WebSocketFrame::decode($encoded);
        
        $this->assertEquals($original->getPayload(), $decoded->getPayload());
        $this->assertEquals($original->getOpcode(), $decoded->getOpcode());
        $this->assertEquals($original->isFin(), $decoded->isFin());
    }

    public function testEncodeDecodeWithMask(): void
    {
        $original = WebSocketFrame::createTextFrame('Masked message');
        $encoded = $original->encode(true);
        $decoded = WebSocketFrame::decode($encoded);
        
        $this->assertEquals($original->getPayload(), $decoded->getPayload());
    }

    public function testLargePayload(): void
    {
        $largeData = str_repeat('x', 70000);
        $frame = WebSocketFrame::createTextFrame($largeData);
        $encoded = $frame->encode();
        $decoded = WebSocketFrame::decode($encoded);
        
        $this->assertEquals($largeData, $decoded->getPayload());
    }
}

class HandshakeTest extends TestCase
{
    public function testParseHeaders(): void
    {
        $request = "GET /chat HTTP/1.1\r\n" .
                   "Host: example.com\r\n" .
                   "Upgrade: websocket\r\n" .
                   "Connection: Upgrade\r\n" .
                   "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n" .
                   "Sec-WebSocket-Version: 13\r\n" .
                   "\r\n";

        $headers = Handshake::parseHeaders($request);
        
        $this->assertEquals('GET', $headers['method']);
        $this->assertEquals('/chat', $headers['path']);
        $this->assertEquals('example.com', $headers['host']);
        $this->assertEquals('websocket', $headers['upgrade']);
        $this->assertEquals('dGhlIHNhbXBsZSBub25jZQ==', $headers['sec-websocket-key']);
    }

    public function testValidateHandshake(): void
    {
        $validHeaders = [
            'host' => 'example.com',
            'upgrade' => 'websocket',
            'connection' => 'Upgrade',
            'sec-websocket-key' => 'dGhlIHNhbXBsZSBub25jZQ==',
            'sec-websocket-version' => '13',
        ];

        $this->assertTrue(Handshake::validateHandshake($validHeaders));
    }

    public function testInvalidHandshake(): void
    {
        $invalidHeaders = [
            'host' => 'example.com',
            'upgrade' => 'websocket',
        ];

        $this->assertFalse(Handshake::validateHandshake($invalidHeaders));
    }

    public function testCreateAcceptKey(): void
    {
        $clientKey = 'dGhlIHNhbXBsZSBub25jZQ==';
        $acceptKey = Handshake::createAcceptKey($clientKey);
        
        $this->assertEquals('s3pPLMBiTxaQ9kYGzzhZRbK+xOo=', $acceptKey);
    }

    public function testCreateResponse(): void
    {
        $clientKey = 'dGhlIHNhbXBsZSBub25jZQ==';
        $response = Handshake::createResponse($clientKey);
        
        $this->assertStringContainsString('HTTP/1.1 101', $response);
        $this->assertStringContainsString('Upgrade: websocket', $response);
        $this->assertStringContainsString('Sec-WebSocket-Accept:', $response);
    }

    public function testParseQueryString(): void
    {
        $path = '/chat?token=abc123&room=general';
        $result = Handshake::parseQueryString($path);
        
        $this->assertEquals('/chat', $result['path']);
        $this->assertEquals('abc123', $result['query']['token']);
        $this->assertEquals('general', $result['query']['room']);
    }
}
