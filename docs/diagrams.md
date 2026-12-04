# Диаграммы

## 1. Диаграмма пакетов

```mermaid
flowchart TD
    subgraph Presentation["Слой представления"]
        MW["Http\\Middleware"]
        REQ["Http\\Requests"]
        CTRL["Http\\Controllers"]
        ADM["Http\\Controllers\\Admin"]
        MOD["Http\\Controllers\\Moderator"]
        AUTH["Http\\Controllers\\Auth"]
        CMD["Console\\Commands"]
    end
    subgraph Business["Слой бизнес-логики"]
        SRV["Services"]
    end
    subgraph Data["Слой данных"]
        MDL["Models"]
    end

    ADM --> CTRL
    MOD --> CTRL
    AUTH --> CTRL
    AUTH --> REQ

    CTRL --> SRV
    ADM --> SRV
    MOD --> SRV
    CMD --> SRV

    CTRL --> MDL
    ADM --> MDL
    MOD --> MDL
    AUTH --> MDL
    REQ --> MDL
    CMD --> MDL
    SRV --> MDL
```

## 2. CrawlerService: до рефакторинга

```mermaid
classDiagram
    class CrawlerService {
        -int found
        -int created
        -int updated
        -int archived
        -int errors
        -array errorDetails
        +run(source, startedBy, trigger) CrawlerLog
        +runApi(source, startedBy, trigger) CrawlerLog
        -reset()
        -crawl(source)
        -getPages(baseUrl, rules) array
        -fetchPage(url) string
        -extractData(item, rules, baseUrl) array
        -extractSkills(raw) array
        -saveOrder(source, data)
        -archiveMissing(source)
    }
    CrawlerService ..> CrawlerSource
    CrawlerService ..> CrawlerLog
    CrawlerService ..> ExternalOrder
    CrawlerService ..> NotificationService
```

## 3. CrawlerService: после рефакторинга

```mermaid
classDiagram
    class CrawlerService {
        -CrawlStats stats
        +run(source, startedBy, trigger) CrawlerLog
        +runApi(source, startedBy, trigger) CrawlerLog
        -startLog(source, startedBy, trigger) CrawlerLog
        -finishLog(log, source)
        -decodeRules(rules) array
        -httpClient(userAgent, accept, timeout) PendingRequest
        -fetchApiItems(source, extractRules) array
        -importApiItem(source, item, extractRules)
        -crawl(source)
        -getPages(baseUrl, rules) array
        -fetchPage(url) string
        -extractData(item, rules, baseUrl) array
        -extractSkills(raw) array
        -saveOrder(source, data, statusForNew)
        -archiveMissing(source)
    }
    class CrawlStats {
        +int found
        +int created
        +int updated
        +int archived
        +int errors
        -array errorDetails
        +addError(message)
        +toLogAttributes() array
    }
    CrawlerService *-- CrawlStats
    CrawlerService ..> CrawlerSource
    CrawlerService ..> CrawlerLog
    CrawlerService ..> ExternalOrder
    CrawlerService ..> NotificationService
```

## 4. OrderController: до рефакторинга

```mermaid
classDiagram
    class OrderController {
        +index(request)
        +show(order)
        +myOrders()
        +create()
        +store(request)
        +edit(order)
        +update(request, order)
        +destroy(order)
        +submitForModeration(order)
        +cancel(order)
        +updateWorkStatus(request, order)
    }
    OrderController ..> Order
    OrderController ..> Category
    OrderController ..> Skill
    OrderController ..> OrderStatusHistory
```

## 5. OrderController: после рефакторинга

```mermaid
classDiagram
    class OrderController {
        -int PUBLIC_PER_PAGE
        -int MY_ORDERS_PER_PAGE
        -array EDITABLE_STATUSES
        -array SORTABLE_COLUMNS
        +index(request)
        +show(order)
        +myOrders()
        +create()
        +store(request)
        +edit(order)
        +update(request, order)
        +destroy(order)
        +submitForModeration(order)
        +cancel(order)
        +updateWorkStatus(request, order)
        -applyFilters(query, request)
        -applySorting(query, request)
        -formOptions() array
        -orderRules() array
        -authorizeOwner(order)
        -abortUnlessEditable(order)
        -recordStatusChange(order, oldStatus, newStatus, comment)
    }
    OrderController ..> Order
    OrderController ..> Category
    OrderController ..> Skill
    OrderController ..> OrderStatusHistory
```